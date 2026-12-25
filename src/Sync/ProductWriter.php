<?php

namespace WPDorna\Sync;

use Throwable;
use WC_Product;
use WPDorna\Support\Logger;
use WPDorna\Support\Money;
use WPDorna\Support\Sku;

/**
 * Puts Dorna product data (price, discount, stock) into WooCommerce products.
 * Shared by the minute sync, the full sync, the import and the single-product button.
 */
class ProductWriter
{
    // Woo has already reduced the stock for orders in this window that Dorna has not received.
    const PENDING_ORDER_WINDOW = 3 * DAY_IN_SECONDS;

    /** The Dorna product id; after the first publish/sync the match no longer depends on the SKU. */
    const META_PRODUCT = '_dorna_product_id';

    /** Explicitly disconnected products must not be matched by SKU again. */
    const META_DISCONNECTED = '_dorna_sync_disconnected';

    /** Specific Dorna products that must not be matched to this Woo item. */
    const META_EXCLUDED_PRODUCTS = '_dorna_excluded_product_ids';

    private $logger;

    public function __construct(Logger $logger)
    {
        $this->logger = $logger;
    }

    /**
     * Normalized SKU => [post ids] for every live product / variation.
     */
    public function sku_map()
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            "SELECT pm.post_id, pm.meta_value AS sku
            FROM {$wpdb->postmeta} pm
            INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
            WHERE pm.meta_key = '_sku'
              AND pm.meta_value <> ''
              AND p.post_type IN ('product', 'product_variation')
              AND p.post_status <> 'trash'
              AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} disconnected
                  WHERE disconnected.post_id = p.ID AND disconnected.meta_key = '_dorna_sync_disconnected'
                    AND disconnected.meta_value = '1')"
        );

        $map = array();
        foreach ((array) $rows as $row) {
            $key = Sku::normalize($row->sku);
            if ($key !== '') {
                $map[$key][] = (int) $row->post_id;
            }
        }

        return $map;
    }

    /**
     * Dorna product id => [post ids] for every live product / variation that carries our meta.
     * Once a product was created or first matched by SKU, changing the SKU in Dorna no longer breaks the sync.
     */
    public function dorna_map()
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            "SELECT pm.post_id, pm.meta_value AS dorna_id
            FROM {$wpdb->postmeta} pm
            INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
            WHERE pm.meta_key = '" . self::META_PRODUCT . "'
              AND pm.meta_value <> ''
              AND p.post_type IN ('product', 'product_variation')
              AND p.post_status <> 'trash'
              AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} disconnected
                  WHERE disconnected.post_id = p.ID AND disconnected.meta_key = '_dorna_sync_disconnected'
                    AND disconnected.meta_value = '1')"
        );

        $map = array();
        foreach ((array) $rows as $row) {
            $id = (int) $row->dorna_id;
            if ($id > 0) {
                $map[$id][] = (int) $row->post_id;
            }
        }

        return $map;
    }

    public function excluded_product_map(array $postIds)
    {
        $postIds = array_values(array_unique(array_filter(array_map('intval', $postIds))));
        if (!$postIds) {
            return array();
        }
        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($postIds), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ({$placeholders})",
            array_merge(array(self::META_EXCLUDED_PRODUCTS), $postIds)
        ));
        $map = array();
        foreach ((array) $rows as $row) {
            foreach ((array) maybe_unserialize($row->meta_value) as $id) {
                if ((int) $id > 0) {
                    $map[(int) $row->post_id][(int) $id] = true;
                }
            }
        }
        return $map;
    }

    /**
     * Product / variation ids (as array keys) of recent orders whose stock Woo
     * already reduced but whose invoice Dorna has not received.
     */
    public function pending_invoice_product_ids()
    {
        $orders = wc_get_orders(array(
            'status'       => array('on-hold', 'processing', 'completed'),
            'limit'        => 200,
            'date_created' => '>' . (time() - self::PENDING_ORDER_WINDOW),
            'meta_key'     => '_dorna_invoice_sent',
            'meta_compare' => 'NOT EXISTS',
        ));

        $ids = array();
        foreach ($orders as $order) {
            foreach ($order->get_items() as $item) {
                $ids[(int) $item->get_product_id()] = true;
                if ($item->get_variation_id()) {
                    $ids[(int) $item->get_variation_id()] = true;
                }
            }
        }

        return $ids;
    }

    /**
     * Writes a batch of Dorna products (keyed by normalized SKU) to the store.
     *
     * @param array $products active Dorna products
     * @param array $inactive normalized SKU => SKU of products Dorna deactivated (reported, not changed)
     * @return array counters plus `matched`: normalized SKUs that exist in the store
     */
    public function apply_batch(array $products, array $inactive = array(), $approved = null, $preview = false)
    {
        $stats = array('updated' => 0, 'unchanged' => 0, 'failed' => 0, 'stock_held' => 0, 'inactive' => 0, 'missing' => 0, 'ambiguous' => 0, 'matched' => array(), 'links' => array(), 'issues' => array(), 'resolved_issue_ids' => array());

        $map = $this->sku_map();
        $dorna = $this->dorna_map();
        $candidateIds = array();
        foreach ($products as $key => $data) {
            $id = isset($data['id']) ? (int) $data['id'] : 0;
            $matches = $id > 0 && !empty($dorna[$id]) ? $dorna[$id] : (isset($map[$key]) ? $map[$key] : array());
            foreach ($matches as $match) {
                $candidateIds[(int) $match] = true;
            }
        }
        $excluded = $this->excluded_product_map(array_keys($candidateIds));

        foreach ($inactive as $key => $sku) {
            if (isset($map[$key])) {
                $stats['inactive']++;
                $stats['matched'][] = $key;
                $this->logger->warning('کالا در درنا غیرفعال است ولی در سایت هست (تغییری نکرد).', array('sku' => $sku));
            }
        }

        $pending  = $products ? $this->pending_invoice_product_ids() : array();
        $currency = get_woocommerce_currency();

        foreach ($products as $key => $data) {
            $dornaId = isset($data['id']) ? (int) $data['id'] : 0;
            $ids = $dornaId > 0 && !empty($dorna[$dornaId]) ? $dorna[$dornaId] : (isset($map[$key]) ? $map[$key] : array());
            $ids = array_values(array_filter($ids, function ($id) use ($excluded, $dornaId) {
                return empty($excluded[(int) $id][$dornaId]);
            }));

            if ($ids === array()) {
                $stats['missing']++;
                continue;
            }

            $stats['matched'][] = $key;

            if (count($ids) > 1) {
                $this->logger->warning('یک کد کالا (SKU) برای چند محصول ثبت شده است.', array('sku' => $data['sku'], 'products' => $ids));

                // Never change several WooCommerce products from one Dorna SKU.
                $stats['ambiguous']++;
                foreach ($ids as $issueId) {
                    $stats['issues'][] = array('dorna_product_id' => $dornaId, 'sku' => (string) $data['sku'], 'woo_product_id' => (int) $issueId, 'woo_variation_id' => 0, 'reason' => 'duplicate_sku');
                }
                continue;
            }

            foreach ($ids as $woo_id) {
                try {
                    $product = wc_get_product($woo_id);
                    if (!$product) {
                        continue;
                    }

                    $knownProduct = (int) get_post_meta($woo_id, self::META_PRODUCT, true);
                    if ($knownProduct > 0 && $dornaId > 0 && $knownProduct !== $dornaId) {
                        $stats['ambiguous']++;
                        $this->logger->warning('محصول سایت به کالای دیگری در درنا وصل است.', array('sku' => $data['sku'], 'product' => $woo_id));
                        $stats['issues'][] = array('dorna_product_id' => $dornaId, 'sku' => (string) $data['sku'], 'woo_product_id' => $product->is_type('variation') ? (int) $product->get_parent_id() : (int) $woo_id, 'woo_variation_id' => $product->is_type('variation') ? (int) $woo_id : 0, 'reason' => 'local_product_link', 'existing_dorna_product_id' => $knownProduct);
                        continue;
                    }

                    $groupId = isset($data['variant_group_id']) ? (int) $data['variant_group_id'] : 0;
                    $parentId = $product->is_type('variation') ? (int) $product->get_parent_id() : 0;
                    $knownGroup = $parentId > 0 ? (int) get_post_meta($parentId, '_dorna_group_id', true) : 0;
                    if ($groupId > 0 && $knownGroup > 0 && $knownGroup !== $groupId) {
                        $stats['ambiguous']++;
                        $stats['issues'][] = array('dorna_product_id' => $dornaId, 'sku' => (string) $data['sku'], 'woo_product_id' => $parentId, 'woo_variation_id' => (int) $woo_id, 'reason' => 'local_group_link', 'expected_dorna_group_id' => $knownGroup);
                        $this->logger->warning('مدل کالا به گروه دیگری در سایت وصل است.', array('sku' => $data['sku'], 'product' => $woo_id));
                        continue;
                    }

                    $link = $this->link_payload($product, $data, $groupId);
                    if ($preview) {
                        if ($dornaId > 0) { $stats['links'][] = $link; }
                        continue;
                    }
                    $linkKey = implode(':', array($dornaId, (int) $link['woo_product_id'], (int) ($link['woo_variation_id'] ?? 0)));
                    if ($approved !== null && empty($approved[$linkKey])) {
                        continue;
                    }

                    // اولین تطبیق با SKU: شناسه‌ی درنا را ثبت کن تا از این به بعد تغییر SKU سینک را نشکند.
                    if ($dornaId > 0 && (string) get_post_meta($woo_id, self::META_PRODUCT, true) === '') {
                        update_post_meta($woo_id, self::META_PRODUCT, $dornaId);
                    }

                    $held = isset($pending[$woo_id]);
                    $held && $stats['stock_held']++;

                    $this->fill($product, $data, $currency, !$held);

                    if ($product->get_changes()) {
                        $product->save();
                        $stats['updated']++;
                    } else {
                        $stats['unchanged']++;
                    }

                    if ($groupId > 0 && $parentId > 0 && $knownGroup === 0) {
                        update_post_meta($parentId, '_dorna_group_id', $groupId);
                    }

                    $stats['links'][] = $this->link_payload($product, $data, $groupId);
                    $stats['resolved_issue_ids'][] = $dornaId;
                } catch (Throwable $e) {
                    $stats['failed']++;
                    $stats['issues'][] = array('dorna_product_id' => $dornaId, 'sku' => (string) $data['sku'], 'woo_product_id' => (int) $woo_id, 'woo_variation_id' => 0, 'reason' => 'write_failed');
                    $this->logger->error('بروزرسانی کالا انجام نشد.', array('sku' => $data['sku'], 'product' => $woo_id, 'reason' => $e->getMessage()));
                }
            }
        }

        return $stats;
    }

    /** @return array<string, mixed> */
    public function link_payload(WC_Product $product, array $data, $groupId)
    {
        $isVariation = $product->is_type('variation');
        $wooProductId = $isVariation ? (int) $product->get_parent_id() : (int) $product->get_id();
        $wooProduct = $isVariation ? wc_get_product($wooProductId) : $product;
        $status = $wooProduct ? $wooProduct->get_status() : 'draft';
        if (!in_array($status, array('draft', 'publish', 'pending', 'trash'), true)) {
            $status = 'draft';
        }

        $images = $wooProduct && $wooProduct->get_image_id() ? 1 : 0;
        if ($wooProduct) {
            $gallery = (string) get_post_meta($wooProductId, '_product_image_gallery', true);
            if ($gallery !== '') {
                $images += count(array_filter(array_map('intval', explode(',', $gallery))));
            }
        }

        return array(
            'dorna_product_id' => isset($data['id']) ? (int) $data['id'] : 0,
            'sku' => (string) ($data['sku'] ?? ''),
            'woo_product_id' => $wooProductId,
            'woo_variation_id' => $isVariation ? (int) $product->get_id() : null,
            'dorna_group_id' => $groupId > 0 ? (int) $groupId : null,
            'status' => $status,
            'edit_url' => admin_url('post.php?post=' . $wooProductId . '&action=edit'),
            'view_url' => get_permalink($wooProductId) ?: '',
            'images_count' => $images,
        );
    }

    /**
     * Sets price / discount (and stock unless it must be held) on the product
     * object. The caller saves.
     */
    public function fill(WC_Product $product, array $data, $currency, $with_stock = true)
    {
        $original   = $data['original_price'] ?? $data['sale_price'] ?? 0;
        $discounted = $data['discounted_price'] ?? null;
        $active     = !empty($data['discount_active']);

        $original   = Money::from_dorna($original, $currency);
        $discounted = Money::from_dorna($discounted, $currency);

        $product->set_regular_price($original);

        if ($active && $discounted !== null) {
            $product->set_sale_price($discounted);
            $product->set_price($discounted);
            if (!empty($data['discount_start_date'])) {
                $product->set_date_on_sale_from(strtotime($data['discount_start_date']));
            }
            if (!empty($data['discount_end_date'])) {
                $product->set_date_on_sale_to(strtotime($data['discount_end_date']));
            }
        } else {
            $product->set_sale_price('');
            $product->set_price($original);
            $product->set_date_on_sale_from('');
            $product->set_date_on_sale_to('');
        }

        $manual = $product->get_meta('_dorna_manual_stock', true) === '1' || !empty($data['site_manual_stock']);
        $actual = isset($data['site_actual_stock']) ? $data['site_actual_stock'] : ($data['stock'] ?? null);
        if ($manual && is_numeric($actual) && $product->get_stock_quantity() !== null) {
            $product->set_manage_stock(true);
            $product->set_stock_quantity(min(max(0, wc_stock_amount($actual)), max(0, wc_stock_amount($product->get_stock_quantity()))));
            return;
        }
        if ($with_stock && !$manual && isset($data['stock']) && is_numeric($data['stock'])) {
            $product->set_manage_stock(true);
            $product->set_stock_quantity(wc_stock_amount($data['stock']));
        }
    }
}
