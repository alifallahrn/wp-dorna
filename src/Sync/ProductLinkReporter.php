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
    const BATCH_SIZE = 100;

    private $client;
    private $lock;

    public function __construct(Client $client, Lock $lock)
    {
        $this->client = $client;
        $this->lock = $lock;
    }

    /** @param array<int, array<string, mixed>> $links */
    public function report(array $links)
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
                return new WP_Error('links_rejected', __('درنا بعضی اتصال‌ها را نپذیرفت؛ کد کالا و اتصال قبلی را بررسی کنید.', 'wp-dorna'));
            }

            foreach (array_keys($batch) as $key) {
                unset($pending[$key]);
            }

            update_option(self::OPTION, $pending, false);

            return true;
        } finally {
            $this->lock->release(self::LOCK);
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
            return true;
        } finally {
            $this->lock->release(self::LOCK);
        }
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
