<?php

namespace WPDorna\Storefront;

use WC_Order;
use WPDorna\Core\Settings;

/**
 * Shows the shipment (carrier + tracking code + link) on the customer's order page and in the order
 * emails, so "where is my parcel?" is answered by the site itself. Data comes from the `_dorna_tracking`
 * meta that Dorna writes; if the site uses the Shipment Tracking plugin, its meta is read as a fallback.
 */
class Tracking
{
    const META = '_dorna_tracking';

    private $settings;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
    }

    public function register()
    {
        add_action('woocommerce_order_details_after_order_table', array($this, 'renderAccount'), 10, 1);
        add_action('woocommerce_email_order_meta', array($this, 'renderEmail'), 10, 4);
    }

    public function renderAccount($order)
    {
        if (!$this->settings->feature_enabled('site_orders')) {
            return;
        }

        if (!$order instanceof WC_Order) {
            return;
        }

        $tracking = $this->data($order);

        if (!$tracking) {
            return;
        }

        ?>
        <section class="wpd-tracking" dir="rtl" style="margin:18px 0;padding:14px 16px;border:1px solid #e5e7eb;border-radius:12px;background:#f9fafb">
            <h3 style="margin:0 0 8px;font-size:15px"><?php esc_html_e('پیگیری مرسوله', 'wp-dorna'); ?></h3>
            <p style="margin:0 0 6px;font-size:13px">
                <?php
                if ($tracking['carrier'] !== '') {
                    printf(esc_html__('سفارش شما با %s ارسال شده است.', 'wp-dorna'), '<strong>' . esc_html($tracking['carrier']) . '</strong>');
                } else {
                    esc_html_e('سفارش شما ارسال شده است.', 'wp-dorna');
                }
                ?>
            </p>
            <?php if ($tracking['code'] !== '') : ?>
                <p style="margin:0 0 6px;font-size:13px">
                    <?php esc_html_e('کد رهگیری:', 'wp-dorna'); ?>
                    <strong dir="ltr" style="display:inline-block"><?php echo esc_html($tracking['code']); ?></strong>
                </p>
            <?php endif; ?>
            <?php if ($tracking['url'] !== '') : ?>
                <p style="margin:0;font-size:13px">
                    <a href="<?php echo esc_url($tracking['url']); ?>" target="_blank" rel="noopener nofollow">
                        <?php esc_html_e('پیگیری مرسوله در سایت شرکت حمل', 'wp-dorna'); ?>
                    </a>
                </p>
            <?php endif; ?>
        </section>
        <?php
    }

    /**
     * @param WC_Order $order
     * @param bool     $sentToAdmin
     * @param bool     $plainText
     * @param mixed    $email
     */
    public function renderEmail($order, $sentToAdmin = false, $plainText = false, $email = null)
    {
        if (!$this->settings->feature_enabled('site_orders')) {
            return;
        }

        if (!$order instanceof WC_Order) {
            return;
        }

        $tracking = $this->data($order);

        if (!$tracking) {
            return;
        }

        if ($plainText) {
            echo "\n" . __('پیگیری مرسوله', 'wp-dorna') . "\n";

            if ($tracking['carrier'] !== '') {
                echo sprintf(__('شرکت حمل: %s', 'wp-dorna'), $tracking['carrier']) . "\n";
            }

            if ($tracking['code'] !== '') {
                echo sprintf(__('کد رهگیری: %s', 'wp-dorna'), $tracking['code']) . "\n";
            }

            if ($tracking['url'] !== '') {
                echo $tracking['url'] . "\n";
            }

            return;
        }

        ?>
        <div dir="rtl" style="margin:16px 0;padding:12px 14px;border:1px solid #e5e7eb;border-radius:10px">
            <h2 style="margin:0 0 8px;font-size:15px"><?php esc_html_e('پیگیری مرسوله', 'wp-dorna'); ?></h2>
            <?php if ($tracking['carrier'] !== '') : ?>
                <p style="margin:0 0 4px"><?php echo esc_html(sprintf(__('شرکت حمل: %s', 'wp-dorna'), $tracking['carrier'])); ?></p>
            <?php endif; ?>
            <?php if ($tracking['code'] !== '') : ?>
                <p style="margin:0 0 4px"><?php echo esc_html(sprintf(__('کد رهگیری: %s', 'wp-dorna'), $tracking['code'])); ?></p>
            <?php endif; ?>
            <?php if ($tracking['url'] !== '') : ?>
                <p style="margin:0"><a href="<?php echo esc_url($tracking['url']); ?>" target="_blank" rel="noopener nofollow"><?php esc_html_e('پیگیری مرسوله', 'wp-dorna'); ?></a></p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * @return array{carrier: string, code: string, url: string}|null
     */
    private function data(WC_Order $order)
    {
        $meta = $order->get_meta(self::META, true);

        if (is_array($meta) && (!empty($meta['code']) || !empty($meta['carrier']))) {
            return array(
                'carrier' => (string) ($meta['carrier_label'] ?? ''),
                'code'    => (string) ($meta['code'] ?? ''),
                'url'     => (string) ($meta['url'] ?? ''),
            );
        }

        // سازگاری با افزونه‌ی Shipment Tracking
        $items = $order->get_meta('_wc_shipment_tracking_items', true);

        if (is_array($items) && $items !== array()) {
            $first = (array) reset($items);

            if (!empty($first['tracking_number'])) {
                return array(
                    'carrier' => (string) ($first['custom_tracking_provider'] ?? $first['tracking_provider'] ?? ''),
                    'code'    => (string) $first['tracking_number'],
                    'url'     => (string) ($first['custom_tracking_link'] ?? ''),
                );
            }
        }

        return null;
    }
}
