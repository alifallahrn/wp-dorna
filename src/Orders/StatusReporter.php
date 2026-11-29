<?php

namespace WPDorna\Orders;

use WC_Order;
use WP_Error;
use WPDorna\Api\Client;
use WPDorna\Support\Logger;

/**
 * Site -> Dorna order updates: cancellation, refunds and payments changed in WooCommerce are sent back,
 * so the invoice in Dorna never stays "paid" or "processing" after the site moved on.
 *
 * A change applied from Dorna carries `_dorna_remote_apply`; that hook is skipped (no echo).
 */
class StatusReporter
{
    const ENDPOINT = 'site/order-status';

    private $client;
    private $logger;

    public function __construct(Client $client, Logger $logger)
    {
        $this->client = $client;
        $this->logger = $logger;
    }

    public function register()
    {
        add_action('woocommerce_order_status_changed', array($this, 'onChange'), 10, 4);
        add_action('woocommerce_payment_complete', array($this, 'onPayment'), 10, 1);
    }

    public function onPayment($orderId)
    {
        $order = wc_get_order($orderId);

        if ($order instanceof WC_Order) {
            $this->report($order);
        }
    }

    /**
     * @param int      $orderId
     * @param string   $from
     * @param string   $to
     * @param WC_Order $order
     */
    public function onChange($orderId, $from, $to, $order)
    {
        if (!$order instanceof WC_Order) {
            $order = wc_get_order($orderId);
        }

        if ($order instanceof WC_Order) {
            $this->report($order);
        }
    }

    private function report(WC_Order $order)
    {
        if ($order->get_meta(Fulfillment::META_REMOTE, true)) {
            return;
        }

        // سفارشی که در درنا ثبت نشده، چیزی برای عوض‌کردن ندارد.
        if (!$order->get_meta(InvoiceState::SENT, true)) {
            return;
        }

        $status = $order->get_status();
        $paid   = $order->get_date_paid() ? '1' : '0';

        $shipping_methods = array();
        foreach ($order->get_shipping_methods() as $shipping) {
            $name = trim((string) $shipping->get_name());
            if ($name !== '') {
                $shipping_methods[] = $name;
            }
        }
        $shipping_method = implode('، ', array_values(array_unique($shipping_methods)));

        if ((string) $order->get_meta('_dorna_reported_status', true) === $status
            && (string) $order->get_meta('_dorna_reported_paid', true) === $paid
            && (string) $order->get_meta('_dorna_reported_shipping_method', true) === $shipping_method) {
            return;
        }

        $result = $this->client->post_data(self::ENDPOINT, array(
            'order_id'          => (string) $order->get_id(),
            'status'            => $status,
            'is_paid'           => $paid === '1',
            'payment_method'    => (string) $order->get_payment_method_title(),
            'payment_method_id' => (string) $order->get_payment_method(),
            'transaction_id'    => (string) $order->get_transaction_id(),
            'shipping_method'   => $shipping_method,
        ));

        if (is_wp_error($result)) {
            $this->logger->warning('وضعیت سفارش به درنا نرسید.', array('order' => $order->get_id(), 'reason' => $result->get_error_message()));

            return;
        }

        $order->update_meta_data('_dorna_reported_status', $status);
        $order->update_meta_data('_dorna_reported_paid', $paid);
        $order->update_meta_data('_dorna_reported_shipping_method', $shipping_method);
        $order->save();
    }
}
