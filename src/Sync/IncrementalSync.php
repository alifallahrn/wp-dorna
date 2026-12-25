<?php

namespace WPDorna\Sync;

use Throwable;
use WPDorna\Api\Client;
use WPDorna\Support\Lock;
use WPDorna\Support\Logger;
use WPDorna\Support\Sku;
use WPDorna\Support\Time;

/**
 * Every minute: fetch what changed in Dorna since the last successful run.
 */
class IncrementalSync
{
    // `since` is sent this far in the past: Dorna stamps updated_at inside a
    // transaction, so a change can become visible after a run already passed it.
    const OVERLAP_SECONDS  = 300;
    const MAX_PAGES        = 500;
    const PAGE_DELAY_MICRO = 500000;
    const LOCK             = 'products';

    private $client;
    private $writer;
    private $full_sync;
    private $lock;
    private $logger;
    private $product_links;

    public function __construct(Client $client, ProductWriter $writer, FullSync $full_sync, Lock $lock, Logger $logger, ProductLinkReporter $productLinks)
    {
        $this->client    = $client;
        $this->writer    = $writer;
        $this->full_sync = $full_sync;
        $this->lock      = $lock;
        $this->logger    = $logger;
        $this->product_links = $productLinks;
    }

    public function run()
    {
        if (FullSync::is_running() || !$this->lock->acquire(self::LOCK, 10 * MINUTE_IN_SECONDS)) {
            return;
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $had_error = Status::get()['last_error'] !== null;

        try {
            $this->sync();
        } catch (Throwable $e) {
            $this->fail('خطای پیش‌بینی‌نشده: ' . $e->getMessage());
        } finally {
            $this->lock->release(self::LOCK);
        }

        // Healthy <-> failing: tell Dorna now, not at the next scheduled heartbeat, so its
        // card never keeps showing a problem that is already over (or hides a new one).
        if (($had_error) !== (Status::get()['last_error'] !== null)) {
            do_action('wp_dorna_state_changed');
        }
    }

    /**
     * auth: the token was refused; network: no answer at all; rate / server: Dorna
     * is busy or down (temporary); other: anything else.
     */
    private static function kind($response)
    {
        $data   = is_wp_error($response) ? $response->get_error_data() : null;
        $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : -1;

        if ($status === 401 || $status === 403) {
            return 'auth';
        }

        if ($status === 0) {
            return 'network';
        }

        if ($status === 429) {
            return 'rate';
        }

        return $status >= 500 ? 'server' : 'other';
    }

    private function fail($message, $kind = 'other')
    {
        $this->logger->error('بروزرسانی خودکار محصولات ناموفق بود.', array('reason' => $message, 'kind' => $kind));
        Status::update(array('last_attempt' => Time::now_iso(), 'last_error' => $message, 'error_kind' => $kind));
    }

    private function sync()
    {
        $since       = Time::shifted_back(Status::synced_until(), self::OVERLAP_SECONDS);
        $fallback_at = Time::now_iso();
        $server_time = null;

        $products = array();
        $inactive = array();
        $page     = 1;

        do {
            $query = array('page' => $page, 'include_inactive' => 1);
            if ($since) {
                $query['since'] = $since;
            }

            $response = $this->client->get_data(Client::PRODUCTS_ENDPOINT . '?' . http_build_query($query));

            // The synced-until time must NOT advance when a page failed, or the
            // changes in that window are lost for good.
            if (is_wp_error($response)) {
                $this->fail(sprintf('صفحه %d: %s', $page, $response->get_error_message()), self::kind($response));
                return;
            }

            if (!isset($response['data']) || !is_array($response['data'])) {
                $this->fail(sprintf('صفحه %d: قالب پاسخ نامعتبر است.', $page));
                return;
            }

            if ($server_time === null && !empty($response['server_time'])) {
                $server_time = $response['server_time'];
            }

            foreach ($response['data'] as $product) {
                $key = Sku::normalize($product['sku'] ?? '');
                if ($key === '') {
                    continue;
                }

                if (isset($product['is_active']) && !$product['is_active']) {
                    $inactive[$key] = $product['sku'];
                    continue;
                }

                if (empty($product['id']) || (int) $product['id'] <= 0) {
                    $this->fail(__('شناسه کالا در پاسخ درنا موجود نیست؛ بروزرسانی انجام نشد.', 'wp-dorna'));
                    return;
                }
                $products[$key] = $product;
            }

            $has_more = isset($response['current_page'], $response['last_page']) && $response['current_page'] < $response['last_page'];
            $page++;

            if ($has_more) {
                usleep(self::PAGE_DELAY_MICRO);
            }
        } while ($has_more && $page <= self::MAX_PAGES);

        $stats = array('fetched' => count($products));

        if ($products || $inactive) {
            $preview = $this->writer->apply_batch($products, $inactive, null, true);
            $approved = $this->product_links->confirm_matches($preview['links']);
            if (is_wp_error($approved)) {
                $this->fail('تأیید اتصال کالاهای سایت ناموفق بود: ' . $approved->get_error_message(), self::kind($approved));
                return;
            }
            $result = $this->writer->apply_batch($products, $inactive, $approved);
            $recorded = $this->product_links->record_writer_issues($result['issues'], $result['resolved_issue_ids']);
            if (is_wp_error($recorded)) {
                $this->fail('ثبت مشکلات کالا ناموفق بود: ' . $recorded->get_error_message(), self::kind($recorded));
                return;
            }
            unset($result['matched'], $result['links'], $result['issues'], $result['resolved_issue_ids']);
            $stats = array_merge($stats, $result);
        }

        // Older queued reports are independent of the matches confirmed above.
        $reported = $this->product_links->report(array(), true);
        if (is_wp_error($reported)) {
            $this->fail('گزارش اتصال کالاهای سایت ناموفق بود: ' . $reported->get_error_message(), self::kind($reported));
            return;
        }
        $stats['links_pending'] = $this->product_links->pending_count();

        $synced_at = $server_time ? $server_time : $fallback_at;
        Status::set_synced_until($synced_at);

        Status::update(array(
            'last_attempt' => Time::now_iso(),
            'last_success' => $synced_at,
            'last_error'   => null,
            'error_kind'   => null,
            'last_stats'   => $stats,
        ));
    }
}
