<?php

namespace WPDorna\Sync;

use WC_Product;
use WP_Error;
use WPDorna\Api\Client;
use WPDorna\Support\Lock;

/**
 * "Update from Dorna" for one product (and its variations).
 */
class SingleSync
{
    private $client;
    private $writer;
    private $product_links;
    private $lock;
    private $last_summary = array();

    public function __construct(Client $client, ProductWriter $writer, ProductLinkReporter $product_links, Lock $lock)
    {
        $this->client = $client;
        $this->writer = $writer;
        $this->product_links = $product_links;
        $this->lock = $lock;
    }

    /**
     * @return true|WP_Error
     */
    public function sync($product_id, $confirmation = '')
    {
        $this->last_summary = array('updated' => 0, 'stock_held' => 0, 'stock_missing' => 0);
        if (!$this->lock->acquire(IncrementalSync::LOCK, 10 * MINUTE_IN_SECONDS)) {
            return new WP_Error('sync_busy', __('همگام‌سازی دیگری در حال انجام است؛ کمی بعد دوباره تلاش کنید.', 'wp-dorna'));
        }
        try {
            if (!$this->lock->acquire(FullSync::LOCK, 10 * MINUTE_IN_SECONDS)) {
                return new WP_Error('sync_busy', __('همگام‌سازی دیگری در حال انجام است؛ کمی بعد دوباره تلاش کنید.', 'wp-dorna'));
            }
            try {
                return $this->sync_locked($product_id, $confirmation);
            } finally {
                $this->lock->release(FullSync::LOCK);
            }
        } finally {
            $this->lock->release(IncrementalSync::LOCK);
        }
    }

    /** Counts from this request, including writes made before a reporting error. */
    public function last_summary()
    {
        return $this->last_summary;
    }

    private function sync_locked($product_id, $confirmation)
    {
        $product = wc_get_product($product_id);
        if (!$product) {
            return new WP_Error('not_found', __('محصول پیدا نشد.', 'wp-dorna'));
        }
        $variable = $product->is_type('variable');
        $targets = $variable ? array_filter(array_map('wc_get_product', $product->get_children())) : array($product);
        if (!$targets) {
            return new WP_Error('no_sku', __('این محصول متغیر، مدل ندارد.', 'wp-dorna'));
        }

        $skipped = array();
        if ($variable) {
            $selected = array();
            foreach ($targets as $target) {
                if (trim((string) $target->get_sku('edit')) === '') {
                    $skipped[] = $target;
                } else {
                    $selected[] = $target;
                }
            }
            $targets = $selected;
            if (!$targets) {
                return new WP_Error('no_sku', __('هیچ مدلی کد کالا ندارد. کد مدل‌های موردنظر را وارد و محصول را ذخیره کنید.', 'wp-dorna'));
            }
        } elseif (trim((string) $product->get_sku('edit')) === '') {
            return new WP_Error('no_sku', __('برای این محصول کد کالا وارد و محصول را ذخیره کنید.', 'wp-dorna'));
        }

        $items = array();
        $changes = array();
        $groups = array();
        $newIds = array();
        $localGroup = $variable ? (int) get_post_meta($product_id, '_dorna_group_id', true) : 0;
        $oldGroup = $localGroup;
        $remote = array();
        $remoteByProduct = array();
        $moves = array();
        $remoteState = $this->client->get_data('site/product-links/' . (int) $product_id);
        if (is_wp_error($remoteState)) {
            $errorData = $remoteState->get_error_data();
            if (!is_array($errorData) || (int) ($errorData['status'] ?? 0) !== 404) {
                return $remoteState;
            }
        } elseif (!isset($remoteState['links']) || !is_array($remoteState['links'])) {
            return new WP_Error('invalid_links', __('وضعیت اتصال کالا از درنا قابل خواندن نیست.', 'wp-dorna'));
        } else {
            foreach ($remoteState['links'] as $remoteLink) {
                if (!is_array($remoteLink)) {
                    continue;
                }
                if (!empty($remoteLink['product_id'])) {
                    $key = (int) ($remoteLink['variation_id'] ?? 0);
                    if (isset($remote[$key])) {
                        return new WP_Error('duplicate_links', __('چند اتصال برای این محصول در درنا ثبت شده است؛ با پشتیبانی تماس بگیرید.', 'wp-dorna'));
                    }
                    $remote[$key] = $remoteLink;
                    $remoteByProduct[(int) $remoteLink['product_id']] = $remoteLink;
                } elseif ($variable && !empty($remoteLink['group_id'])) {
                    $oldGroup = (int) $remoteLink['group_id'];
                }
            }
        }
        foreach ($targets as $target) {
            if (get_post_meta($target->get_id(), ProductWriter::META_DISCONNECTED, true) === '1') {
                return new WP_Error('disconnected', __('اتصال این کالا قطع شده؛ برای همگام سازی دوباره، اول اتصالش را برقرار کنید.', 'wp-dorna'));
            }
            $sku = trim((string) $target->get_sku('edit'));
            $data = $this->client->get_data(Client::PRODUCT_BY_SKU_ENDPOINT . '/' . rawurlencode($sku));
            if (is_wp_error($data)) {
                $status = $data->get_error_data();
                if (is_array($status) && isset($status['status']) && $status['status'] === 404) {
                    return new WP_Error('not_in_dorna', sprintf(__('کالایی با کد %s در درنا پیدا نشد.', 'wp-dorna'), $sku));
                }
                return $data;
            }
            $newId = (int) ($data['id'] ?? 0);
            if (in_array($newId, array_map('intval', (array) get_post_meta($target->get_id(), ProductWriter::META_EXCLUDED_PRODUCTS, true)), true)) {
                return new WP_Error('disconnected', __('اتصال این کالا قطع شده؛ برای همگام سازی دوباره، اول اتصالش را برقرار کنید.', 'wp-dorna'));
            }
            if ($newId <= 0 || empty($data['sku'])) {
                return new WP_Error('missing_product_id', __('اطلاعات کالا از درنا کامل دریافت نشد؛ دوباره تلاش کنید.', 'wp-dorna'));
            }
            if (isset($newIds[$newId])) {
                return new WP_Error('duplicate_product', __('چند مدل به یک کالای درنا اشاره می‌کنند. کد مدل‌ها را بررسی کنید.', 'wp-dorna'));
            }
            $newIds[$newId] = true;
            $localId = (int) get_post_meta($target->get_id(), ProductWriter::META_PRODUCT, true);
            $remoteKey = $variable ? (int) $target->get_id() : 0;
            $remoteLink = $remote[$remoteKey] ?? array();
            $remoteId = (int) ($remoteLink['product_id'] ?? 0);
            $oldId = $remoteId ?: $localId;
            $previous = $remoteByProduct[$newId] ?? array();
            $previousVariation = (int) ($previous['variation_id'] ?? 0);
            $targetVariation = $variable ? (int) $target->get_id() : 0;
            if ($variable && $previousVariation > 0 && $previousVariation !== $targetVariation) {
                // Read the current database row, not a possibly stale WooCommerce object cache.
                global $wpdb;
                $oldStatus = $wpdb->get_var($wpdb->prepare("SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $previousVariation));
                if ($wpdb->last_error !== '') {
                    return new WP_Error('previous_variation_lookup_failed', __('بررسی مدل قبلی در پایگاه داده انجام نشد؛ اتصال تغییر نکرد. دوباره تلاش کنید.', 'wp-dorna'));
                }
                if ($oldStatus !== null && $oldStatus !== 'trash') {
                    return new WP_Error('previous_variation_exists', sprintf(__('مدل قبلی %1$d برای کد %2$s هنوز در پایگاه داده سایت وجود دارد؛ قبل از تغییر اتصال، آن مدل را بررسی کنید.', 'wp-dorna'), $previousVariation, $sku));
                }
                if ($oldId && $oldId !== $newId) {
                    return new WP_Error('multiple_link_changes', __('اتصال کالای درنا و شناسه مدل سایت هر دو تغییر کرده‌اند؛ ابتدا اتصال مدل قبلی را بررسی کنید.', 'wp-dorna'));
                }
                $oldId = $newId;
                $moves[] = array('sku' => $sku, 'old_variation_id' => $previousVariation, 'new_variation_id' => $targetVariation);
            }
            $group = (int) ($data['variant_group_id'] ?? 0);
            if ($variable) {
                $groups[$group] = true;
            }
            $items[] = array('target' => $target, 'data' => $data, 'old' => $oldId, 'local' => $localId, 'remote' => $remoteId, 'new' => $newId, 'group' => $group, 'previous_variation' => $previousVariation !== $targetVariation ? $previousVariation : 0);
            $oldIds = array_unique(array_filter(array($localId, $remoteId)));
            foreach ($oldIds as $previousId) {
                if ($previousId === $newId) {
                    continue;
                }
                $identity = $previousId === $remoteId ? $remoteLink : array();
                if (empty($identity['name'])) {
                    $old = $this->client->get_data('site/product-identity/' . $previousId);
                    $identity = !is_wp_error($old) && isset($old['product']) && is_array($old['product']) ? $old['product'] : array();
                }
                $changes[] = array('old_id' => $previousId, 'old_name' => (string) ($identity['name'] ?? ''), 'old_sku' => (string) ($identity['sku'] ?? ''),
                    'new_id' => $newId, 'new_name' => (string) ($data['name'] ?? ''), 'new_sku' => (string) $data['sku']);
            }
        }
        if ($variable && count($groups) > 1) {
            return new WP_Error('mixed_groups', __('مدل‌های این محصول متعلق به گروه‌های متفاوت در درنا هستند. کد همه مدل‌ها را بررسی و ذخیره کنید.', 'wp-dorna'));
        }
        $newGroup = $variable ? (int) array_key_first($groups) : 0;
        $relink = $changes !== array() || $moves !== array() || ($oldGroup > 0 && $oldGroup !== $newGroup) || ($localGroup > 0 && $localGroup !== $newGroup);
        if ($variable && (($oldGroup > 0 && $oldGroup !== $newGroup) || ($localGroup > 0 && $localGroup !== $newGroup))) {
            foreach ($skipped as $target) {
                if ((int) get_post_meta($target->get_id(), ProductWriter::META_PRODUCT, true) > 0 || isset($remote[(int) $target->get_id()])) {
                    return new WP_Error('linked_variation_skipped', __('گروه درنا در حال تغییر است، اما بعضی مدل‌های بدون کد هنوز به گروه قبلی متصل‌اند. برای بررسی همه اتصال‌ها، کد آن مدل‌ها را نیز وارد و محصول را ذخیره کنید.', 'wp-dorna'));
                }
            }
        }
        $snapshot = array('product' => (int) $product_id, 'old_group' => $oldGroup, 'local_group' => $localGroup, 'new_group' => $newGroup, 'items' => array());
        foreach ($items as $item) {
            $snapshot['items'][] = array((int) $item['target']->get_id(), $item['old'], $item['local'], $item['remote'], $item['new'], (string) $item['data']['sku'], $item['previous_variation']);
        }
        $token = wp_hash(wp_json_encode($snapshot), 'nonce');
        if ($relink && !hash_equals($token, (string) $confirmation)) {
            return new WP_Error('product_link_conflict', __('اتصال قبلی با کدهای ذخیره‌شده متفاوت است. اتصال‌های زیر را بررسی کنید.', 'wp-dorna'), array(
                'confirmation' => $token, 'changes' => $changes, 'moves' => $moves, 'old_group' => $oldGroup, 'new_group' => $newGroup,
            ));
        }

        if ($relink && count($items) > 100) {
            return new WP_Error('too_many_variations', __('تغییر اتصال محصولات دارای بیش از ۱۰۰ مدل پشتیبانی نمی‌شود؛ با پشتیبانی تماس بگیرید.', 'wp-dorna'));
        }
        $links = array();
        foreach ($items as $item) {
            $link = $this->writer->link_payload($item['target'], $item['data'], $item['group']);
            $link['old_product_id'] = $item['old'];
            if ($item['previous_variation'] > 0) { $link['old_woo_variation_id'] = $item['previous_variation']; }
            $links[] = $link;
        }
        if ($relink) {
            $result = $this->product_links->relink($oldGroup, $links);
            if (is_wp_error($result)) {
                return new WP_Error('product_relink_failed', __('تغییر اتصال در درنا تأیید نشد. مطمئن شوید کالای جدید به محصول دیگری وصل نیست و دوباره تلاش کنید.', 'wp-dorna'));
            }
        }

        if (!$relink) {
            foreach ($links as &$link) { unset($link['old_product_id']); }
            unset($link);
            $approved = $this->product_links->confirm_matches($links);
            if (is_wp_error($approved)) {
                $data = $approved->get_error_data();
                $status = is_array($data) ? (int) ($data['status'] ?? -1) : -1;
                if ($status === 0) {
                    $message = __('ارتباط با درنا برقرار نشد؛ اتصال سرور سایت را بررسی و دوباره تلاش کنید.', 'wp-dorna');
                } elseif ($status === 401 || $status === 403) {
                    $message = __('درنا اتصال سایت را نپذیرفت؛ تنظیمات اتصال را بررسی کنید.', 'wp-dorna');
                } elseif ($status === 422) {
                    $labels = array('dorna_product_id' => 'شناسه کالای درنا', 'sku' => 'کد کالا', 'woo_product_id' => 'شناسه محصول سایت', 'woo_variation_id' => 'شناسه مدل سایت', 'dorna_group_id' => 'شناسه گروه درنا', 'status' => 'وضعیت محصول سایت', 'edit_url' => 'نشانی ویرایش محصول', 'view_url' => 'نشانی محصول', 'images_count' => 'تعداد تصاویر');
                    $invalid = array();
                    $errors = $data['body']['errors'] ?? array();
                    foreach (is_array($errors) ? $errors : array() as $field => $unused) {
                        if (preg_match('/^items\.(\d+)\.([a-z_]+)$/', (string) $field, $match) && isset($links[(int) $match[1]], $labels[$match[2]])) {
                            $invalid[] = (string) $links[(int) $match[1]]['sku'] . ': ' . $labels[$match[2]];
                        } elseif ($field === 'items') {
                            $invalid[] = __('فهرست کالاها', 'wp-dorna');
                        }
                    }
                    $message = $invalid
                        ? __('درنا این اطلاعات را نامعتبر دانست:', 'wp-dorna') . "\n" . implode("\n", array_slice($invalid, 0, 10))
                        : __('درنا درخواست اتصال را نامعتبر دانست (کد ۴۲۲)، اما فیلد خطادار را مشخص نکرد.', 'wp-dorna');
                } elseif ($status === 429) {
                    $message = __('درنا به‌دلیل تعداد درخواست‌ها موقتاً اتصال را تأیید نکرد (کد ۴۲۹)؛ کمی بعد دوباره تلاش کنید.', 'wp-dorna');
                } elseif ($status >= 500) {
                    $message = sprintf(__('سرور درنا هنگام بررسی اتصال خطا داد (کد %d)؛ برای علت دقیق، گزارش سرور را بررسی کنید.', 'wp-dorna'), $status);
                } elseif (in_array($approved->get_error_code(), array('links_busy', 'links_unconfirmed'), true)) {
                    $message = $approved->get_error_message();
                } else {
                    $message = __('پاسخ درنا برای تأیید اتصال نامعتبر بود؛ دوباره تلاش کنید.', 'wp-dorna');
                }
                return new WP_Error('product_link_report_failed', $message);
            }
            if (count($approved) !== count($links)) {
                $issues = $this->product_links->issues();
                $messages = array();
                foreach ($links as $link) {
                    $key = implode(':', array((int) $link['dorna_product_id'], (int) $link['woo_product_id'], (int) ($link['woo_variation_id'] ?? 0)));
                    if (!isset($approved[$key]) && isset($issues[$key])) {
                        $messages[] = (string) $link['sku'] . ' — ' . ProductLinkReporter::describe_issue($issues[$key]);
                    }
                }
                return new WP_Error('product_link_report_failed', __('بروزرسانی انجام نشد. اتصال این کالاها تأیید نشد:', 'wp-dorna') . "\n" . implode("\n", array_slice($messages, 0, 10)));
            }
        }

        $currency = get_woocommerce_currency();
        $pending = $this->writer->pending_invoice_product_ids();
        foreach ($items as $item) {
            $target = $item['target'];
            $held = isset($pending[$target->get_id()]);
            $this->writer->fill($target, $item['data'], $currency, !$held);
            $target->save();
            $this->last_summary['updated']++;
            if ($held) {
                $this->last_summary['stock_held']++;
            } elseif (!isset($item['data']['stock']) || !is_numeric($item['data']['stock'])) {
                $this->last_summary['stock_missing']++;
            }
            update_post_meta($target->get_id(), ProductWriter::META_PRODUCT, $item['new']);
        }
        if ($variable && $newGroup > 0) {
            update_post_meta($product_id, '_dorna_group_id', $newGroup);
        } elseif ($variable && $oldGroup > 0 && $relink) {
            delete_post_meta($product_id, '_dorna_group_id');
        }
        return true;
    }
}
