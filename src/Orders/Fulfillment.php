<?php

namespace WPDorna\Orders;

use WC_Order;
use WP_Error;
use WPDorna\Storefront\OrderStatus;
use WPDorna\Support\Logger;

/**
 * Applies a shipment/status command from Dorna to a WooCommerce order.
 *
 *  - ready     -> the custom "آماده ارسال" status (or processing if that status is off)
 *  - completed -> completed + tracking meta + a customer note + the common Shipment Tracking meta
 *
 * While the change is applied, `_dorna_remote_apply` is set so the reverse reporter does not echo the
 * same status back to Dorna (no ping-pong).
 */
class Fulfillment
{
    const META_TRACKING = '_dorna_tracking';
    const META_REMOTE   = '_dorna_remote_apply';
    const READY_STATUS  = 'wc-dorna-ready';

    private $logger;

    public function __construct(Logger $logger)
    {
        $this->logger = $logger;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|WP_Error
     */
    public function apply(array $payload)
    {
        $orderId = (int) ($payload['order_id'] ?? 0);
        $order   = $orderId > 0 ? wc_get_order($orderId) : false;

        if (!$order) {
            return new WP_Error('not_found', 'این سفارش در سایت پیدا نشد.');
        }

        $stage = (string) ($payload['stage'] ?? '');

        if (!in_array($stage, array('ready', 'completed'), true)) {
            return new WP_Error('stage', 'مرحله‌ی سفارش معتبر نیست.');
        }

        $carrier     = (string) ($payload['carrier'] ?? '');
        $carrierName = (string) ($payload['carrier_label'] ?? '');
        $tracking    = trim((string) ($payload['tracking_code'] ?? ''));
        $trackingUrl = (string) ($payload['tracking_url'] ?? '');
        $note        = trim((string) ($payload['note'] ?? ''));
        $shippedAt   = (string) ($payload['shipped_at'] ?? '');

        $target = $stage === 'completed' ? 'completed' : (OrderStatus::isEnabled() ? self::READY_STATUS : 'processing');

        $order->update_meta_data(self::META_REMOTE, '1');
        $order->save();

        $trackingSaved = false;

        if ($stage === 'completed' && $carrier !== '') {
            $this->saveTracking($order, $carrier, $carrierName, $tracking, $trackingUrl, $shippedAt, $note);
            $trackingSaved = true;

            $this->addCustomerNote($order, $this->trackingNote($carrierName, $tracking, $trackingUrl, $note));
        }

        if ($order->get_status() !== $this->bareStatus($target)) {
            $order->update_status($this->bareStatus($target), '', false);
        }

        $order->delete_meta_data(self::META_REMOTE);
        // از این به بعد همین وضعیت «آخرین چیزی است که سایت می‌داند»؛ تغییر دستی بعدی به درنا خبر داده می‌شود.
        $order->update_meta_data('_dorna_reported_status', $order->get_status());
        $order->update_meta_data('_dorna_reported_paid', $order->get_date_paid() ? '1' : '0');
        $order->save();

        return array(
            'order_id'      => $orderId,
            'status'        => $order->get_status(),
            'tracking_saved' => $trackingSaved,
            'tracking_code' => $tracking,
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|WP_Error
     */
    public function status(array $payload)
    {
        $orderId = (int) ($payload['order_id'] ?? 0);
        $order   = $orderId > 0 ? wc_get_order($orderId) : false;

        if (!$order) {
            return new WP_Error('not_found', 'این سفارش در سایت پیدا نشد.');
        }

        return array(
            'order_id' => $orderId,
            'status'   => $order->get_status(),
            'is_paid'  => (bool) $order->get_date_paid(),
            'total'    => (float) $order->get_total(),
            'tracking' => $order->get_meta(self::META_TRACKING, true) ?: null,
        );
    }

    private function saveTracking(WC_Order $order, $carrier, $carrierName, $tracking, $trackingUrl, $shippedAt, $note)
    {
        $when = $shippedAt !== '' ? strtotime($shippedAt) : time();

        $order->update_meta_data(self::META_TRACKING, array(
            'carrier'       => $carrier,
            'carrier_label' => $carrierName,
            'code'          => $tracking,
            'url'           => $trackingUrl,
            'shipped_at'    => $when ? gmdate('c', $when) : '',
            'note'          => $note,
        ));

        // اگر افزونه‌ی Shipment Tracking نصب باشد، همان UI و ایمیل‌های خودش هم کار می‌کنند.
        $items = $order->get_meta('_wc_shipment_tracking_items', true);
        $items = is_array($items) ? $items : array();
        $known = false;

        foreach ($items as $row) {
            if (is_array($row) && (string) ($row['tracking_number'] ?? '') === $tracking) {
                $known = true;
                break;
            }
        }

        if (!$known && $tracking !== '') {
            $items[] = array(
                'tracking_provider'        => '',
                'custom_tracking_provider' => $carrierName,
                'custom_tracking_link'     => $trackingUrl,
                'tracking_number'          => $tracking,
                'date_shipped'             => $when ?: time(),
            );

            $order->update_meta_data('_wc_shipment_tracking_items', $items);
        }
    }

    private function addCustomerNote(WC_Order $order, $text)
    {
        if ($text === '') {
            return;
        }

        // یادداشت مشتری در «حساب من» دیده می‌شود؛ ایمیل جداگانه‌اش را خاموش می‌کنیم تا با ایمیل
        // «سفارش تکمیل شد» دوتایی نشود.
        add_filter('woocommerce_email_enabled_customer_note', array($this, 'suppressNoteEmail'), 99);
        $order->add_order_note($text, 1, false);
        remove_filter('woocommerce_email_enabled_customer_note', array($this, 'suppressNoteEmail'), 99);
    }

    public function suppressNoteEmail()
    {
        return false;
    }

    private function trackingNote($carrierName, $tracking, $trackingUrl, $note)
    {
        $parts = array();

        $parts[] = $carrierName !== ''
            ? sprintf('سفارش شما با %s ارسال شد.', $carrierName)
            : 'سفارش شما ارسال شد.';

        if ($tracking !== '') {
            $parts[] = 'کد رهگیری: ' . $tracking;
        }

        if ($trackingUrl !== '') {
            $parts[] = 'پیگیری مرسوله: ' . $trackingUrl;
        }

        if ($note !== '') {
            $parts[] = $note;
        }

        return implode(' ', $parts);
    }

    /** 'wc-completed' -> 'completed' (برای update_status) */
    private function bareStatus($status)
    {
        return strpos($status, 'wc-') === 0 ? substr($status, 3) : $status;
    }
}
