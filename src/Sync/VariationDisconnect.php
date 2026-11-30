<?php

namespace WPDorna\Sync;

use Throwable;
use WP_Error;
use WPDorna\Support\Lock;

/** Disconnect one variation while excluding concurrent product syncs. */
class VariationDisconnect
{
    private $reporter;
    private $lock;

    public function __construct(ProductLinkReporter $reporter, Lock $lock)
    {
        $this->reporter = $reporter;
        $this->lock = $lock;
    }

    public function disconnect($parentId, $variationId, $expectedId)
    {
        if (!$this->lock->acquire(IncrementalSync::LOCK, 10 * MINUTE_IN_SECONDS)) {
            return new WP_Error('sync_busy', __('همگام‌سازی در حال انجام است؛ کمی بعد دوباره تلاش کنید.', 'wp-dorna'));
        }
        try {
            if (!$this->lock->acquire(FullSync::LOCK, 10 * MINUTE_IN_SECONDS)) {
                return new WP_Error('sync_busy', __('همگام‌سازی در حال انجام است؛ کمی بعد دوباره تلاش کنید.', 'wp-dorna'));
            }
            try {
                return $this->disconnect_locked($parentId, $variationId, $expectedId);
            } finally {
                $this->lock->release(FullSync::LOCK);
            }
        } finally {
            $this->lock->release(IncrementalSync::LOCK);
        }
    }

    private function disconnect_locked($parentId, $variationId, $expectedId)
    {
        $isVariation = (int) $variationId > 0;
        $targetId = $isVariation ? (int) $variationId : (int) $parentId;
        $variation = wc_get_product($targetId);
        if (!$variation || ($isVariation && (!$variation->is_type('variation') || (int) $variation->get_parent_id() !== (int) $parentId))
            || (!$isVariation && !$variation->is_type('simple'))) {
            return new WP_Error('invalid_variation', __('محصول یا مدل پیدا نشد؛ صفحه را دوباره باز کنید.', 'wp-dorna'));
        }
        $linkedId = (int) get_post_meta($targetId, ProductWriter::META_PRODUCT, true);
        if ($linkedId <= 0 || $linkedId !== (int) $expectedId) {
            return new WP_Error('link_changed', __('اتصال این کالا تغییر کرده است؛ صفحه را دوباره باز کنید.', 'wp-dorna'));
        }
        $result = $this->reporter->unlink_variation($parentId, $variationId, $linkedId);
        if (is_wp_error($result)) {
            return new WP_Error('unlink_failed', __('قطع اتصال در درنا تأیید نشد. اتصال و کد کالا در سایت حفظ شد؛ دوباره تلاش کنید.', 'wp-dorna'));
        }
        try {
            $variation->set_sku('');
            $variation->save();
        } catch (Throwable $e) {
            return new WP_Error('sku_save_failed', __('اتصال در درنا قطع شد، اما پاک‌کردن کد در سایت انجام نشد؛ دوباره تلاش کنید.', 'wp-dorna'));
        }
        delete_post_meta($targetId, ProductWriter::META_PRODUCT);
        delete_post_meta($targetId, '_dorna_group_id');
        delete_post_meta($targetId, '_dorna_product_name');
        $parent = wc_get_product($parentId);
        if ($isVariation && $parent && $parent->is_type('variable')) {
            $hasLinks = false;
            foreach ($parent->get_children() as $childId) {
                if ((int) get_post_meta($childId, ProductWriter::META_PRODUCT, true) > 0) {
                    $hasLinks = true;
                    break;
                }
            }
            if (!$hasLinks) {
                delete_post_meta($parentId, '_dorna_group_id');
            }
        }
        return true;
    }
}
