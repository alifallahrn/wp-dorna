<?php

namespace WPDorna\Sync;

use WP_Error;
use WPDorna\Api\Client;
use WPDorna\Support\Lock;

/**
 * Persists and reports WooCommerce matches discovered by product sync.
 * Failed reports remain queued and are retried on the next sync run.
 */
class ProductLinkReporter
{
    const OPTION = 'wp_dorna_pending_product_links';
    const LOCK = 'product_links';
    const ISSUES_OPTION = 'wp_dorna_product_link_issues';
    const BATCH_SIZE = 100;

    private $client;
    private $lock;

    public function __construct(Client $client, Lock $lock)
    {
        $this->client = $client;
        $this->lock = $lock;
    }

    /** @param array<int, array<string, mixed>> $links */
    public function report(array $links, $continueOnRejected = false)
    {
        if (!$this->lock->acquire(self::LOCK, 5 * MINUTE_IN_SECONDS)) {
            return new WP_Error('links_busy', __('گزارش اتصال کالاها در حال انجام است.', 'wp-dorna'));
        }

        try {
            $pending = $this->pending();

            foreach ($links as $link) {
                if (!is_array($link) || (int) ($link['dorna_product_id'] ?? 0) <= 0) {
                    continue;
                }

                $key = implode(':', array(
                    (int) $link['dorna_product_id'],
                    (int) ($link['woo_product_id'] ?? 0),
                    (int) ($link['woo_variation_id'] ?? 0),
                ));
                $pending[$key] = $link;
            }

            update_option(self::OPTION, $pending, false);

            if ($pending === array()) {
                return true;
            }

            // The Dorna endpoint accepts at most 100 items per request.
            $batch = array_slice($pending, 0, self::BATCH_SIZE, true);
            $response = $this->client->post_data('site/product-sync', array('items' => array_values($batch)));

            if (is_wp_error($response)) {
                return $response;
            }

            if ((isset($response['conflicts']) && (int) $response['conflicts'] > 0)
                || (isset($response['ignored']) && (int) $response['ignored'] > 0)) {
                $rejected = isset($response['rejected']) && is_array($response['rejected']) ? $response['rejected'] : null;
                $items = array_values($batch);
                $keys = array_keys($batch);
                $bad = array();
                if ($rejected !== null && isset($response['matched']) && (int) $response['matched'] === count($items) - count($rejected)
                    && count($rejected) === (int) ($response['conflicts'] ?? 0) + (int) ($response['ignored'] ?? 0)) {
                    foreach ($rejected as $entry) {
                        if (!isset($entry['index']) || !is_int($entry['index']) || !isset($items[$entry['index']]) || isset($bad[$entry['index']])) {
                            $bad = array();
                            break;
                        }
                        $bad[$entry['index']] = true;
                    }
                }
                if ($bad) {
                    $issues = $this->issues();
                    $names = array();
                    foreach ($items as $index => $item) {
                        if (isset($bad[$index])) {
                            $rejection = array();
                            foreach ($rejected as $entry) {
                                if ($entry['index'] === $index) { $rejection = $entry; break; }
                            }
                            $issues[$keys[$index]] = array('sku' => (string) ($item['sku'] ?? ''), 'woo_product_id' => (int) $item['woo_product_id'], 'woo_variation_id' => (int) ($item['woo_variation_id'] ?? 0), 'reason' => (string) ($rejection['reason'] ?? 'existing_link'));
                            foreach (array('existing_woo_product_id', 'existing_woo_variation_id', 'existing_dorna_product_id', 'expected_dorna_group_id') as $field) {
                                if (!empty($rejection[$field]) && is_numeric($rejection[$field])) { $issues[$keys[$index]][$field] = (int) $rejection[$field]; }
                            }
                            if (isset($rejection['expected_sku']) && is_string($rejection['expected_sku'])) { $issues[$keys[$index]]['expected_sku'] = $rejection['expected_sku']; }
                            $names[] = (string) ($item['sku'] ?? '') . ' (شناسه سایت: ' . (int) (!empty($item['woo_variation_id']) ? $item['woo_variation_id'] : $item['woo_product_id']) . ')';
                        } else {
                            unset($issues[$keys[$index]]);
                        }
                        unset($pending[$keys[$index]]);
                    }
                    update_option(self::OPTION, $pending, false);
                    update_option(self::ISSUES_OPTION, $issues, false);
                    if ($continueOnRejected) { return true; }
                    return new WP_Error('links_rejected', sprintf(__('اتصال این کالاها تأیید نشد: %s. کد کالا و اتصال قبلی را بررسی کنید.', 'wp-dorna'), implode('، ', array_slice($names, 0, 10))));
                }
                return new WP_Error('links_rejected', __('درنا بعضی اتصال‌ها را نپذیرفت؛ کد کالا و اتصال قبلی را بررسی کنید.', 'wp-dorna'));
            }

            $issues = $this->issues();
            foreach (array_keys($batch) as $key) {
                unset($pending[$key], $issues[$key]);
            }
            update_option(self::ISSUES_OPTION, $issues, false);

            update_option(self::OPTION, $pending, false);

            return true;
        } finally {
            $this->lock->release(self::LOCK);
        }
    }

    /** Confirm precisely these matches before a caller changes stock or price.
     * @return array<string, bool>|WP_Error
     */
    public function confirm_matches(array $links)
    {
        if (!$this->lock->acquire(self::LOCK, 5 * MINUTE_IN_SECONDS)) {
            return new WP_Error('links_busy', __('گزارش اتصال کالاها در حال انجام است.', 'wp-dorna'));
        }
        try {
            $approved = array();
            $issues = $this->issues();
            $pending = $this->pending();
            foreach (array_chunk($links, self::BATCH_SIZE) as $batch) {
                $response = $this->client->post_data('site/product-sync', array('items' => $batch));
                if (is_wp_error($response)) { return $response; }
                $rejected = $response['rejected'] ?? array();
                $matched = $response['matched'] ?? null;
                $conflicts = $response['conflicts'] ?? 0;
                $ignored = $response['ignored'] ?? 0;
                if (!is_array($rejected) || !is_numeric($matched) || !is_numeric($conflicts) || !is_numeric($ignored)
                    || (int) $matched < 0 || (int) $conflicts < 0 || (int) $ignored < 0
                    || (int) $matched + count($rejected) !== count($batch)
                    || count($rejected) !== (int) $conflicts + (int) $ignored) {
                    return new WP_Error('links_unconfirmed', __('پاسخ درنا تعداد یا جزئیات اتصال‌های ردشده را کامل مشخص نکرد؛ نسخه درنا را بررسی کنید.', 'wp-dorna'));
                }
                $bad = array();
                foreach ($rejected as $entry) {
                    if (!is_array($entry) || !isset($entry['index']) || !is_int($entry['index'])
                        || !isset($batch[$entry['index']]) || isset($bad[$entry['index']])) {
                        return new WP_Error('links_unconfirmed', __('پاسخ اتصال کالاها نامعتبر بود؛ دوباره تلاش کنید.', 'wp-dorna'));
                    }
                    $bad[$entry['index']] = $entry;
                }
                foreach ($batch as $index => $link) {
                    $key = implode(':', array((int) $link['dorna_product_id'], (int) $link['woo_product_id'], (int) ($link['woo_variation_id'] ?? 0)));
                    unset($pending[$key]);
                    if (isset($bad[$index])) {
                        $issues[$key] = array('sku' => (string) ($link['sku'] ?? ''), 'woo_product_id' => (int) $link['woo_product_id'], 'woo_variation_id' => (int) ($link['woo_variation_id'] ?? 0), 'reason' => (string) ($bad[$index]['reason'] ?? 'existing_link'));
                        foreach (array('existing_woo_product_id', 'existing_woo_variation_id', 'existing_dorna_product_id', 'expected_dorna_group_id') as $field) {
                            if (!empty($bad[$index][$field]) && is_numeric($bad[$index][$field])) { $issues[$key][$field] = (int) $bad[$index][$field]; }
                        }
                        if (isset($bad[$index]['expected_sku']) && is_string($bad[$index]['expected_sku'])) { $issues[$key]['expected_sku'] = $bad[$index]['expected_sku']; }
                    } else {
                        $approved[$key] = true;
                        unset($issues[$key]);
                    }
                }
                update_option(self::OPTION, $pending, false);
                update_option(self::ISSUES_OPTION, $issues, false);
            }
            return $approved;
        } finally {
            $this->lock->release(self::LOCK);
        }
    }

    /** A concise, safe explanation for a rejected match. */
    public static function describe_issue(array $issue)
    {
        $reason = (string) ($issue['reason'] ?? 'existing_link');
        $site = (int) ($issue['existing_woo_product_id'] ?? 0);
        $variation = (int) ($issue['existing_woo_variation_id'] ?? 0);
        $dorna = (int) ($issue['existing_dorna_product_id'] ?? 0);
        switch ($reason) {
            case 'product_link':
                return $variation > 0
                    ? sprintf(__('این کالای درنا قبلاً به محصول سایت %1$d و مدل %2$d وصل شده است؛ اتصال قبلی را بررسی کنید.', 'wp-dorna'), $site, $variation)
                    : sprintf(__('این کالای درنا قبلاً به محصول سایت %d وصل شده است؛ اتصال قبلی را بررسی کنید.', 'wp-dorna'), $site);
            case 'target_link':
                return $dorna > 0
                    ? sprintf(__('این مدل سایت قبلاً به کالای درنا با شناسه %d وصل شده است؛ اتصال قبلی را بررسی کنید.', 'wp-dorna'), $dorna)
                    : __('این محصول سایت اتصال دیگری دارد؛ اتصال قبلی را بررسی کنید.', 'wp-dorna');
            case 'group_link':
            case 'group_batch':
                return sprintf(__('گروه این کالا به محصول سایت %d وصل است؛ اتصال گروه و مدل‌ها را بررسی کنید.', 'wp-dorna'), $site);
            case 'product_missing':
                return __('کالا در کسب‌وکار متصل پیدا نشد؛ حساب اتصال و وجود کالا را بررسی کنید.', 'wp-dorna');
            case 'sku_mismatch':
                return sprintf(__('کد ثبت‌شده برای کالا در درنا «%s» است؛ کد محصول سایت را بررسی کنید.', 'wp-dorna'), (string) ($issue['expected_sku'] ?? ''));
            case 'group_mismatch':
                return sprintf(__('گروه ثبت‌شده برای این کالا در درنا با اطلاعات سایت متفاوت است (شناسه گروه درنا: %d).', 'wp-dorna'), (int) ($issue['expected_dorna_group_id'] ?? 0));
            case 'local_product_link':
                return sprintf(__('این مدل در خود سایت به کالای درنا با شناسه %d وصل شده است؛ اتصال قبلی را بررسی کنید.', 'wp-dorna'), $dorna);
            case 'local_group_link':
                return sprintf(__('گروه ثبت‌شده روی محصول سایت با شناسه گروه %d متفاوت است؛ اتصال گروه را بررسی کنید.', 'wp-dorna'), (int) ($issue['expected_dorna_group_id'] ?? 0));
            case 'product_or_sku':
                return __('کالا یا کد آن در درنا تأیید نشد؛ کد کالا و حساب متصل را بررسی کنید.', 'wp-dorna');
            case 'group':
                return __('گروه کالا با درنا یکسان نیست؛ گروه و مدل کالا را بررسی کنید.', 'wp-dorna');
            case 'duplicate_product':
                return __('چند مدل سایت به یک کالای درنا اشاره می‌کنند؛ کدهای مدل‌ها را بررسی کنید.', 'wp-dorna');
            case 'duplicate_site_product':
                return __('چند کالای درنا به یک مدل سایت اشاره می‌کنند؛ اتصال مدل را بررسی کنید.', 'wp-dorna');
            default:
                return __('کالا یا مدل سایت اتصال دیگری دارد؛ اتصال قبلی را بررسی کنید.', 'wp-dorna');
        }
    }

    /** Replace an explicitly confirmed link and remove stale queued reports for the same item. */
    public function relink($oldGroup, array $links)
    {
        if (!$this->lock->acquire(self::LOCK, 5 * MINUTE_IN_SECONDS)) {
            return new WP_Error('links_busy', __('گزارش اتصال کالاها در حال انجام است.', 'wp-dorna'));
        }
        try {
            $response = $this->client->post_data('site/product-relink', array('old_group_id' => (int) $oldGroup, 'items' => $links));
            if (is_wp_error($response)) {
                return $response;
            }
            if (empty($response['relinked'])) {
                return new WP_Error('relink_unconfirmed', __('درنا تغییر اتصال را تأیید نکرد.', 'wp-dorna'));
            }
            $pending = $this->pending();
            foreach ($pending as $key => $item) {
                foreach ($links as $link) {
                    if ((int) ($item['woo_product_id'] ?? 0) === (int) $link['woo_product_id']
                        && (int) ($item['woo_variation_id'] ?? 0) === (int) ($link['woo_variation_id'] ?? 0)) {
                        unset($pending[$key]);
                        break;
                    }
                }
            }
            update_option(self::OPTION, $pending, false);
            foreach ($links as $link) {
                $this->clear_issues_for($link['woo_product_id'], $link['woo_variation_id'] ?? 0);
            }
            return true;
        } finally {
            $this->lock->release(self::LOCK);
        }
    }

    /** Register the selected variation immediately; do not mistake an older queued batch for confirmation. */
    public function connect_variation(array $link)
    {
        if (!$this->lock->acquire(self::LOCK, 5 * MINUTE_IN_SECONDS)) {
            return new WP_Error('links_busy', __('گزارش اتصال کالاها در حال انجام است؛ دوباره تلاش کنید.', 'wp-dorna'));
        }
        try {
            $response = $this->client->post_data('site/product-sync', array('items' => array($link)));
            if (is_wp_error($response)) {
                return new WP_Error('link_unconfirmed', __('درنا اتصال را تأیید نکرد؛ دوباره همین کالا را انتخاب کنید.', 'wp-dorna'));
            }
            if (!isset($response['matched']) || (int) $response['matched'] !== 1 || !empty($response['conflicts']) || !empty($response['ignored'])) {
                return new WP_Error('link_conflict', __('اتصال ثبت نشد؛ ممکن است کالا یا گروه آن به محصول دیگری در سایت متصل باشد.', 'wp-dorna'));
            }
            $pending = $this->pending();
            foreach ($pending as $key => $item) {
                if ((int) ($item['woo_product_id'] ?? 0) === (int) $link['woo_product_id'] && (int) ($item['woo_variation_id'] ?? 0) === (int) ($link['woo_variation_id'] ?? 0)) {
                    unset($pending[$key]);
                }
            }
            update_option(self::OPTION, $pending, false);
            $this->clear_issues_for($link['woo_product_id'], $link['woo_variation_id'] ?? 0);
            return true;
        } finally {
            $this->lock->release(self::LOCK);
        }
    }

    /** Confirm the unlink remotely and remove any queued report for this variation. */
    public function unlink_variation($parentId, $variationId, $dornaId)
    {
        if (!$this->lock->acquire(self::LOCK, 5 * MINUTE_IN_SECONDS)) {
            return new WP_Error('links_busy', __('گزارش اتصال کالاها در حال انجام است.', 'wp-dorna'));
        }
        try {
            $response = $this->client->post_data('site/product-unlink', array(
                'woo_product_id' => (int) $parentId,
                'woo_variation_id' => (int) $variationId > 0 ? (int) $variationId : null,
                'dorna_product_id' => (int) $dornaId,
            ));
            if (is_wp_error($response)) {
                return $response;
            }
            if (empty($response['unlinked'])) {
                return new WP_Error('unlink_unconfirmed', __('درنا قطع اتصال را تأیید نکرد.', 'wp-dorna'));
            }
            $pending = $this->pending();
            foreach ($pending as $key => $item) {
                if ((int) ($item['woo_product_id'] ?? 0) === (int) $parentId && (int) ($item['woo_variation_id'] ?? 0) === (int) $variationId) {
                    unset($pending[$key]);
                }
            }
            update_option(self::OPTION, $pending, false);
            $this->clear_issues_for($parentId, $variationId);
            return true;
        } finally {
            $this->lock->release(self::LOCK);
        }
    }

    /** Record local matching failures without dropping previously unresolved items. */
    public function record_writer_issues(array $found, array $resolved)
    {
        if (!$this->lock->acquire(self::LOCK, 5 * MINUTE_IN_SECONDS)) {
            return new WP_Error('links_busy', __('گزارش اتصال کالاها در حال انجام است.', 'wp-dorna'));
        }
        try {
            $issues = $this->issues();
            foreach ($issues as $key => $issue) {
                if (strpos((string) $key, 'writer:') === 0 && in_array((int) ($issue['dorna_product_id'] ?? 0), $resolved, true)) {
                    unset($issues[$key]);
                }
            }
            foreach ($found as $issue) {
                $key = 'writer:' . (int) $issue['dorna_product_id'] . ':' . (int) $issue['woo_product_id'] . ':' . (int) $issue['woo_variation_id'];
                $issues[$key] = $issue;
            }
            update_option(self::ISSUES_OPTION, $issues, false);
            return true;
        } finally {
            $this->lock->release(self::LOCK);
        }
    }

    /** Remove resolved issues only after the remote operation confirms the change. */
    private function clear_issues_for($parentId, $variationId)
    {
        $issues = $this->issues();
        foreach ($issues as $key => $issue) {
            if ((int) ($issue['woo_product_id'] ?? 0) === (int) $parentId
                && (int) ($issue['woo_variation_id'] ?? 0) === (int) $variationId) {
                unset($issues[$key]);
            }
        }
        update_option(self::ISSUES_OPTION, $issues, false);
    }

    /** Conflicts remain visible until a later report confirms the same link. */
    public function issues()
    {
        $issues = get_option(self::ISSUES_OPTION, array());
        return is_array($issues) ? $issues : array();
    }

    public function pending_count()
    {
        return count($this->pending());
    }

    /** @return array<string, array<string, mixed>> */
    private function pending()
    {
        $pending = get_option(self::OPTION, array());

        return is_array($pending) ? $pending : array();
    }
}
