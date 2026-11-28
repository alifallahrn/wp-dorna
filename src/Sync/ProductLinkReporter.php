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

            foreach (array_keys($batch) as $key) {
                unset($pending[$key]);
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
