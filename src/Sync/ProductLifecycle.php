<?php

namespace WPDorna\Sync;

use WP_Error;
use WPDorna\Publish\ProductPublisher;
use WPDorna\Support\Lock;

/** Performs a site product lifecycle operation while sync and reports are paused. */
class ProductLifecycle
{
    private $lock;

    public function __construct(Lock $lock)
    {
        $this->lock = $lock;
    }

    public function execute(array $payload, $commandId, $secret = '')
    {
        $mode = (string) ($payload['mode'] ?? '');
        $parentId = (int) ($payload['woo_product_id'] ?? 0);
        $variationId = (int) ($payload['woo_variation_id'] ?? 0);
        $subjectId = (int) ($payload['subject']['id'] ?? 0);
        $kind = (string) ($payload['subject']['type'] ?? '');
        if (!in_array($mode, array('delete', 'disconnect'), true) || $parentId <= 0 || $subjectId <= 0 || !in_array($kind, array('product', 'group'), true)) {
            return new WP_Error('invalid_request', 'درخواست کالا معتبر نیست.');
        }
        $identity = array($mode, $parentId, $kind, $subjectId, (string) ($payload['operation_id'] ?? ''));
        if ($variationId > 0) {
            $identity[] = $variationId;
        }
        $fingerprint = hash('sha256', wp_json_encode($identity));
        $receiptKey = 'wp_dorna_lifecycle_' . md5((string) $commandId . ':' . hash('sha256', (string) $secret) . ':' . $fingerprint);
        $locks = array(IncrementalSync::LOCK, FullSync::LOCK, ProductLinkReporter::LOCK);
        $acquired = array();
        try {
            foreach ($locks as $name) {
                if (!$this->lock->acquire($name, 10 * MINUTE_IN_SECONDS)) {
                    return new WP_Error('sync_busy', 'همگام سازی در حال انجامه؛ دوباره تلاش کن.');
                }
                $acquired[] = $name;
            }
            $receipt = get_option($receiptKey);
            $sameReceipt = is_array($receipt) && ($receipt['fingerprint'] ?? '') === $fingerprint;
            $parent = wc_get_product($parentId);
            if (!$parent) {
                if ($mode === 'delete' && $sameReceipt) {
                    return array('woo_product_id' => $parentId, 'mode' => $mode);
                }
                return new WP_Error('not_found', 'کالا توی سایت پیدا نشد؛ وضعیت رو بررسی کن.');
            }
            if ($variationId > 0) {
                return $this->disconnectVariation($parent, $parentId, $variationId, $subjectId, $kind, $mode, $receiptKey, $fingerprint, $receipt, $sameReceipt);
            }
            $meta = $kind === 'group' ? '_dorna_group_id' : ProductWriter::META_PRODUCT;
            if (($kind === 'group' && !$parent->is_type('variable')) || ($kind === 'product' && !$parent->is_type('simple')) || (!$sameReceipt && (int) get_post_meta($parentId, $meta, true) !== $subjectId)) {
                return new WP_Error('link_changed', 'اتصال کالا تغییر کرده؛ صفحه رو دوباره باز کن.');
            }
            if ($sameReceipt) {
                $ids = (array) ($receipt['ids'] ?? array());
            } else {
                $ids = $kind === 'group' ? array_map('intval', $parent->get_children()) : array($parentId);
                if ($kind === 'group') {
                    $ids = array_values(array_filter($ids, function ($id) {
                        return (int) get_post_meta($id, ProductWriter::META_PRODUCT, true) > 0;
                    }));
                }
                if (!add_option($receiptKey, array('fingerprint' => $fingerprint, 'ids' => $ids), '', 'no')) {
                    throw new \RuntimeException('Could not store the lifecycle command receipt.');
                }
            }
            $pending = get_option(ProductLinkReporter::OPTION, array());
            foreach ((array) $pending as $key => $item) {
                if ((int) ($item['woo_product_id'] ?? 0) === $parentId) {
                    unset($pending[$key]);
                }
            }
            update_option(ProductLinkReporter::OPTION, $pending, false);
            if ($mode === 'disconnect') {
                foreach ($ids as $id) {
                    update_post_meta($id, ProductWriter::META_DISCONNECTED, '1');
                    delete_post_meta($id, ProductWriter::META_PRODUCT);
                    delete_post_meta($id, '_dorna_group_id');
                    delete_post_meta($id, '_dorna_product_name');
                }
                delete_post_meta($parentId, '_dorna_group_id');
            } else {
                $wasQuiet = ProductPublisher::$quiet;
                ProductPublisher::$quiet = true;
                try {
                    $parent->delete(true);
                } finally {
                    ProductPublisher::$quiet = $wasQuiet;
                }
                if (wc_get_product($parentId)) {
                    throw new \RuntimeException('The site product could not be completely deleted.');
                }
            }
            return array('woo_product_id' => $parentId, 'mode' => $mode);
        } finally {
            foreach (array_reverse($acquired) as $name) {
                $this->lock->release($name);
            }
        }
    }

    private function disconnectVariation($parent, $parentId, $variationId, $subjectId, $kind, $mode, $receiptKey, $fingerprint, $receipt, $sameReceipt)
    {
        $variation = wc_get_product($variationId);
        if ($kind !== 'product' || $mode !== 'disconnect' || !$parent->is_type('variable') || !$variation
            || !$variation->is_type('variation') || (int) $variation->get_parent_id() !== $parentId) {
            return new WP_Error('invalid_variation', 'مدل کالا توی سایت پیدا نشد؛ وضعیتش رو بررسی کن.');
        }

        $linkedId = (int) get_post_meta($variationId, ProductWriter::META_PRODUCT, true);
        if (!$sameReceipt) {
            $receipt = array('fingerprint' => $fingerprint, 'outcome' => $linkedId > 0 && $linkedId !== $subjectId ? 'different_link' : 'disconnected', 'had_expected_link' => $linkedId === $subjectId);
            if (!add_option($receiptKey, $receipt, '', 'no')) {
                throw new \RuntimeException('Could not store the lifecycle command receipt.');
            }
        }

        if (!empty($receipt['done'])) {
            return array('woo_product_id' => $parentId, 'woo_variation_id' => $variationId, 'mode' => $mode, 'outcome' => $receipt['outcome']);
        }

        $excluded = array_values(array_unique(array_filter(array_map('intval', (array) get_post_meta($variationId, ProductWriter::META_EXCLUDED_PRODUCTS, true)))));
        if (!in_array($subjectId, $excluded, true)) {
            $excluded[] = $subjectId;
            update_post_meta($variationId, ProductWriter::META_EXCLUDED_PRODUCTS, $excluded);
        }
        if (!in_array($subjectId, array_map('intval', (array) get_post_meta($variationId, ProductWriter::META_EXCLUDED_PRODUCTS, true)), true)) {
            throw new \RuntimeException('Could not save the product sync exclusion.');
        }

        // Preserve any newer or unrelated link; only remove the expected Dorna identity.
        if (!empty($receipt['had_expected_link']) && (int) get_post_meta($variationId, ProductWriter::META_PRODUCT, true) === $subjectId) {
            delete_post_meta($variationId, ProductWriter::META_PRODUCT);
            delete_post_meta($variationId, '_dorna_group_id');
            delete_post_meta($variationId, '_dorna_product_name');
            if ((int) get_post_meta($variationId, ProductWriter::META_PRODUCT, true) === $subjectId) {
                throw new \RuntimeException('Could not remove the expected product identity.');
            }
        }

        $pending = get_option(ProductLinkReporter::OPTION, array());
        foreach ((array) $pending as $key => $item) {
            if ((int) ($item['woo_product_id'] ?? 0) === $parentId
                && (int) ($item['woo_variation_id'] ?? 0) === $variationId
                && (int) ($item['dorna_product_id'] ?? 0) === $subjectId) {
                unset($pending[$key]);
            }
        }
        update_option(ProductLinkReporter::OPTION, $pending, false);
        foreach ((array) get_option(ProductLinkReporter::OPTION, array()) as $item) {
            if ((int) ($item['woo_product_id'] ?? 0) === $parentId
                && (int) ($item['woo_variation_id'] ?? 0) === $variationId
                && (int) ($item['dorna_product_id'] ?? 0) === $subjectId) {
                throw new \RuntimeException('Could not clear the stale product link report.');
            }
        }

        $receipt['done'] = true;
        update_option($receiptKey, $receipt, false);
        $savedReceipt = get_option($receiptKey);
        if (!is_array($savedReceipt) || empty($savedReceipt['done'])) {
            throw new \RuntimeException('Could not finalize the lifecycle command receipt.');
        }

        return array('woo_product_id' => $parentId, 'woo_variation_id' => $variationId, 'mode' => $mode, 'outcome' => $receipt['outcome']);
    }
}
