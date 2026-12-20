<?php

namespace WPDorna\Rest;

use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WPDorna\Core\Settings;
use WPDorna\Media\MediaImporter;
use WPDorna\Orders\Fulfillment;
use WPDorna\Publish\ProductPublisher;
use WPDorna\Support\Lock;
use WPDorna\Support\Logger;
use WPDorna\Support\Signature;
use WPDorna\Support\Site;
use WPDorna\Sync\ProductLifecycle;

/**
 * POST /wp-json/wp-dorna/v1/command — the only entrance for Dorna into this site.
 *
 * Security: HMAC-SHA256 over (timestamp + raw body) with the site key Dorna issued, a fresh timestamp,
 * the site origin header, a body cap and a rate limit. Only the whitelisted command types run.
 * Idempotency: the command id is cached with its result, so Dorna's retry never creates a product twice.
 */
class CommandController
{
    const ROUTE = 'wp-dorna/v1';
    const MAX_BODY = 2097152; // 2 MB
    const MAX_PER_MINUTE = 240;
    const RESULT_TTL = 86400;

    const TYPES = array(
        'ping',
        'product.publish',
        'product.lifecycle',
        'media.upload',
        'product.details',
        'product.stock',
        'product.status',
        'order.apply',
        'order.status',
    );

    private $settings;
    private $publisher;
    private $media;
    private $fulfillment;
    private $lock;
    private $logger;

    public function __construct(Settings $settings, ProductPublisher $publisher, MediaImporter $media, Fulfillment $fulfillment, Lock $lock, Logger $logger)
    {
        $this->settings    = $settings;
        $this->publisher   = $publisher;
        $this->media       = $media;
        $this->fulfillment = $fulfillment;
        $this->lock        = $lock;
        $this->logger      = $logger;
    }

    public function register()
    {
        add_action('rest_api_init', function () {
            register_rest_route(self::ROUTE, '/command', array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle'),
                'permission_callback' => '__return_true',
            ));
        });
    }

    /**
     * @return WP_REST_Response
     */
    public function handle(WP_REST_Request $request)
    {
        $started = microtime(true);
        $body    = (string) $request->get_body();

        if (strlen($body) > self::MAX_BODY) {
            return $this->error('too_large', 'حجم درخواست بیش از حد است.', 413);
        }

        if (!$this->withinRateLimit()) {
            return $this->error('rate_limited', 'درخواست‌های سایت زیاد است؛ کمی بعد دوباره تلاش کنید.', 429);
        }

        $origin = (string) $request->get_header('X-Dorna-Site');

        if (!Signature::sameSite(Site::origin(), $origin)) {
            return $this->error('site_mismatch', 'آدرس سایت با اتصال درنا یکی نیست.', 403);
        }

        $secret = (string) $this->settings->site_key();

        if ($secret === '') {
            return $this->error('no_key', 'کلید اتصال سایت هنوز ساخته نشده؛ چند دقیقه بعد دوباره تلاش کنید.', 409);
        }

        $timestamp = (string) $request->get_header('X-Dorna-Timestamp');
        $signature = (string) $request->get_header('X-Dorna-Signature');

        if (!Signature::check($timestamp, $body, $secret, $signature)) {
            $this->logger->warning('امضای درخواست فرمان درنا پذیرفته نشد.', array('ip' => isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : ''));

            return $this->error('bad_signature', 'امضای درخواست معتبر نیست.', 401);
        }

        $data = json_decode($body, true);

        if (!is_array($data)) {
            return $this->error('bad_body', 'بدنه‌ی درخواست قابل خواندن نیست.', 400);
        }

        $id   = isset($data['id']) ? (string) $data['id'] : '';
        $type = isset($data['type']) ? (string) $data['type'] : '';

        if (!preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $id)) {
            return $this->error('bad_id', 'شناسه‌ی فرمان معتبر نیست.', 400);
        }

        if (!in_array($type, self::TYPES, true)) {
            return $this->error('unknown_type', 'این نوع فرمان پشتیبانی نمی‌شود.', 400);
        }

        $requiredFeature = in_array($type, array('product.publish', 'product.lifecycle', 'media.upload', 'product.details', 'product.stock', 'product.status'), true)
            ? 'site_product_publishing'
            : ($type === 'order.apply' ? 'site_orders' : null);
        if ($requiredFeature !== null && !$this->settings->feature_enabled($requiredFeature)) {
            return $this->error('feature_disabled', 'این قابلیت برای کسب و کار فعال نیست.', 403);
        }

        // Only authenticated publishing/media commands may need extra execution time.
        if (in_array($type, array('product.publish', 'product.lifecycle', 'media.upload'), true) && function_exists('set_time_limit')) {
            @set_time_limit(180);
        }

        $payload = isset($data['payload']) && is_array($data['payload']) ? $data['payload'] : array();
        $cacheKey = $this->cacheKey($id, $type, $secret, $payload);
        $cached   = get_transient($cacheKey);

        if (is_array($cached)) {
            return new WP_REST_Response($cached, 200);
        }

        $lockName = 'cmd_' . (in_array($type, array('ping', 'product.lifecycle'), true) ? md5($cacheKey) : md5($id));

        if (!$this->lock->acquire($lockName, 120)) {
            return $this->error('busy', 'این فرمان همین حالا در حال انجام است.', 409);
        }

        try {
            $result  = $this->dispatch($type, $payload, $id, $secret);

            if (is_wp_error($result)) {
                $response = array(
                    'ok'    => false,
                    'error' => array('code' => $result->get_error_code(), 'message' => $result->get_error_message()),
                );
                $status = 422;

                // خطای منطقی (کد تکراری، کالای نامعتبر) با تکرار درست نمی‌شود؛ نتیجه کش می‌شود.
                set_transient($cacheKey, $response, self::RESULT_TTL);
            } else {
                $response = array('ok' => true, 'result' => $result);
                $status   = 200;
                set_transient($cacheKey, $response, self::RESULT_TTL);
            }

            $this->logger->info('فرمان درنا اجرا شد.', array(
                'command' => $id,
                'type'    => $type,
                'status'  => $status,
                'ms'      => (int) round((microtime(true) - $started) * 1000),
            ));

            return new WP_REST_Response($response, $status);
        } catch (Throwable $e) {
            $this->logger->error('فرمان درنا با خطای داخلی متوقف شد.', array('command' => $id, 'type' => $type, 'reason' => $e->getMessage()));

            // 500 کش نمی‌شود تا درنا بتواند دوباره تلاش کند.
            return $this->error('internal', 'خطای داخلی سایت؛ دوباره تلاش می‌شود.', 500);
        } finally {
            $this->lock->release($lockName);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|WP_Error
     */
    private function dispatch($type, array $payload, $commandId, $secret)
    {
        switch ($type) {
            case 'ping':
                return array('site' => Site::origin(), 'version' => WP_DORNA_VERSION, 'time' => gmdate('c'), 'capabilities' => $this->settings->capabilities());
            case 'product.publish':
                return $this->publisher->publish($payload);
            case 'product.lifecycle':
                return (new ProductLifecycle($this->lock))->execute($payload, $commandId, $secret);
            case 'media.upload':
                return $this->media->upload($payload);
            case 'product.stock':
                return $this->publisher->stock($payload);
            case 'product.details':
                return $this->publisher->details($payload);
            case 'product.status':
                return $this->publisher->statuses($payload);
            case 'order.apply':
                return $this->fulfillment->apply($payload);
            case 'order.status':
                return $this->fulfillment->status($payload);
        }

        return new WP_Error('unknown_type', 'این نوع فرمان پشتیبانی نمی‌شود.');
    }

    private function withinRateLimit()
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
        $key = 'wp_dorna_cmd_rate_' . md5($ip);
        $count = (int) get_transient($key);

        if ($count >= self::MAX_PER_MINUTE) {
            return false;
        }

        set_transient($key, $count + 1, MINUTE_IN_SECONDS);

        return true;
    }

    private function cacheKey($id, $type, $secret, array $payload)
    {
        if (in_array($type, array('ping', 'product.lifecycle'), true)) {
            return 'wp_dorna_cmd_v2_' . md5($id . ':' . $type . ':' . hash('sha256', $secret) . ':' . hash('sha256', wp_json_encode($payload)));
        }

        return 'wp_dorna_cmd_' . md5($id);
    }

    /**
     * @return WP_REST_Response
     */
    private function error($code, $message, $status)
    {
        return new WP_REST_Response(array(
            'ok'    => false,
            'error' => array('code' => $code, 'message' => $message),
        ), $status);
    }
}
