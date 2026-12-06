<?php

namespace WPDorna\Sync;

use Throwable;
use WP_Error;
use WPDorna\Api\Client;
use WPDorna\Support\Lock;

/** Connect one WooCommerce variation to a selected Dorna product. */
class VariationConnect
{
    private $client;
    private $writer;
    private $reporter;
    private $lock;

    public function __construct(Client $client, ProductWriter $writer, ProductLinkReporter $reporter, Lock $lock)
    {
        $this->client = $client;
        $this->writer = $writer;
        $this->reporter = $reporter;
        $this->lock = $lock;
    }

    public function search($query)
    {
        $query = trim((string) $query);
        $hasMbstring = function_exists('mb_strlen');
        $length = $hasMbstring ? mb_strlen($query) : strlen($query);
        if ($length < 2 || $length > ($hasMbstring ? 100 : 400)) {
            return new WP_Error('invalid_query', __('حداقل دو نویسه از نام یا کد کالا را وارد کنید.', 'wp-dorna'));
        }
        $result = $this->client->get_data('site/products-search?q=' . rawurlencode($query));
        if (is_wp_error($result)) {
            return $result;
        }
        if (!isset($result['products']) || !is_array($result['products'])) {
            return new WP_Error('invalid_search', __('نتیجه جست‌وجو از درنا قابل خواندن نیست.', 'wp-dorna'));
        }
        return $result;
    }

    public function connect($parentId, $variationId, $dornaId, $sku)
    {
        if (!$this->lock->acquire(IncrementalSync::LOCK, 10 * MINUTE_IN_SECONDS)) {
            return new WP_Error('sync_busy', __('همگام‌سازی دیگری در حال انجام است؛ کمی بعد دوباره تلاش کنید.', 'wp-dorna'));
        }
        try {
            if (!$this->lock->acquire(FullSync::LOCK, 10 * MINUTE_IN_SECONDS)) {
                return new WP_Error('sync_busy', __('همگام‌سازی دیگری در حال انجام است؛ کمی بعد دوباره تلاش کنید.', 'wp-dorna'));
            }
            try {
                return $this->connect_locked($parentId, $variationId, $dornaId, $sku);
            } finally {
                $this->lock->release(FullSync::LOCK);
            }
        } finally {
            $this->lock->release(IncrementalSync::LOCK);
        }
    }

    private function connect_locked($parentId, $variationId, $dornaId, $sku)
    {
        $isVariation = (int) $variationId > 0;
        $targetId = $isVariation ? (int) $variationId : (int) $parentId;
        $variation = wc_get_product($targetId);
        if (!$variation || ($isVariation && (!$variation->is_type('variation') || (int) $variation->get_parent_id() !== (int) $parentId))
            || (!$isVariation && !$variation->is_type('simple'))) {
            return new WP_Error('invalid_variation', __('محصول یا مدل پیدا نشد؛ صفحه را دوباره باز کنید.', 'wp-dorna'));
        }
        if ((int) get_post_meta($targetId, ProductWriter::META_PRODUCT, true) > 0) {
            return new WP_Error('already_linked', __('این کالا قبلاً به درنا متصل شده است؛ صفحه را دوباره باز کنید.', 'wp-dorna'));
        }
        $sku = trim((string) $sku);
        if ((int) $dornaId <= 0 || $sku === '') {
            return new WP_Error('invalid_selection', __('کالای موردنظر را دوباره جست‌وجو و انتخاب کنید.', 'wp-dorna'));
        }
        $data = $this->client->get_data(Client::PRODUCT_BY_SKU_ENDPOINT . '/' . rawurlencode($sku));
        if (is_wp_error($data)) {
            return $data;
        }
        if ((int) ($data['id'] ?? 0) !== (int) $dornaId || (string) ($data['sku'] ?? '') !== $sku) {
            return new WP_Error('selection_changed', __('اطلاعات کالا تغییر کرده است؛ دوباره جست‌وجو کنید.', 'wp-dorna'));
        }
        $price = $data['original_price'] ?? $data['sale_price'] ?? null;
        if (!is_numeric($price)) {
            return new WP_Error('invalid_price', __('قیمت کالا از درنا دریافت نشد؛ دوباره تلاش کنید.', 'wp-dorna'));
        }
        $group = (int) ($data['variant_group_id'] ?? 0);
        $knownGroup = $isVariation ? (int) get_post_meta($parentId, '_dorna_group_id', true) : 0;
        $remote = $this->client->get_data('site/product-links/' . (int) $parentId);
        if (is_wp_error($remote)) {
            return $remote;
        }
        if (!isset($remote['links']) || !is_array($remote['links'])) {
            return new WP_Error('invalid_links', __('وضعیت اتصال کالا از درنا قابل خواندن نیست.', 'wp-dorna'));
        }
        foreach ($remote['links'] as $existing) {
            $remoteGroup = (int) ($existing['group_id'] ?? 0);
            if ($isVariation && $remoteGroup > 0 && $remoteGroup !== $group) {
                return new WP_Error('group_conflict', __('این کالا به گروه دیگری در درنا تعلق دارد. یک مدل از گروه متصل به این محصول انتخاب کنید.', 'wp-dorna'));
            }
        }
        if ($knownGroup > 0 && $knownGroup !== $group) {
            return new WP_Error('group_conflict', __('این کالا به گروه دیگری در درنا تعلق دارد. یک مدل از گروه متصل به این محصول انتخاب کنید.', 'wp-dorna'));
        }
        try {
            // WooCommerce validates SKU uniqueness here, before Dorna is changed.
            $variation->set_sku($sku);
        } catch (Throwable $e) {
            return new WP_Error('duplicate_sku', __('این کد کالا در محصول دیگری از سایت استفاده شده است.', 'wp-dorna'));
        }
        $link = $this->writer->link_payload($variation, $data, $group);
        $reported = $this->reporter->connect_variation($link);
        if (is_wp_error($reported)) {
            return $reported;
        }
        try {
            $pending = $this->writer->pending_invoice_product_ids();
            $held = isset($pending[$targetId]);
            $this->writer->fill($variation, $data, get_woocommerce_currency(), !$held);
            $variation->save();
            update_post_meta($targetId, ProductWriter::META_PRODUCT, (int) $dornaId);
            delete_post_meta($targetId, ProductWriter::META_DISCONNECTED);
            $excluded = array_values(array_filter(array_map('intval', (array) get_post_meta($targetId, ProductWriter::META_EXCLUDED_PRODUCTS, true)), function ($id) use ($dornaId) { return $id !== (int) $dornaId; }));
            if ($excluded) {
                update_post_meta($targetId, ProductWriter::META_EXCLUDED_PRODUCTS, $excluded);
            } else {
                delete_post_meta($targetId, ProductWriter::META_EXCLUDED_PRODUCTS);
            }
            update_post_meta($targetId, '_dorna_product_name', (string) ($data['name'] ?? ''));
            if ($isVariation && $group > 0 && !$knownGroup) {
                update_post_meta($parentId, '_dorna_group_id', $group);
            }
        } catch (Throwable $e) {
            return new WP_Error('local_save_failed', __('اتصال در درنا ثبت شد، اما ذخیره کالا در سایت کامل نشد؛ دوباره همین کالا را انتخاب کنید.', 'wp-dorna'));
        }
        return array('sku' => $sku, 'name' => (string) ($data['name'] ?? ''), 'id' => (int) $dornaId, 'stock_held' => $held, 'stock_available' => isset($data['stock']) && is_numeric($data['stock']));
    }
}
