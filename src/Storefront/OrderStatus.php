<?php

namespace WPDorna\Storefront;

/**
 * The extra order status «آماده ارسال» for site orders. It shows in WooCommerce's order list, the
 * customer's order page and the admin screens; the seller can turn it off in the plugin settings, in
 * which case "ready" simply stays "processing".
 */
class OrderStatus
{
    const KEY = 'wc-dorna-ready';

    public static function isEnabled()
    {
        $options = get_option(WP_DORNA_OPTION_NAME, array());

        if (is_array($options) && array_key_exists('enabled_features', $options)
            && !in_array('site_orders', (array) $options['enabled_features'], true)) {
            return false;
        }

        return !is_array($options) || !array_key_exists('ready_status', $options) || !empty($options['ready_status']);
    }

    public static function label()
    {
        return __('آماده ارسال', 'wp-dorna');
    }

    public function register()
    {
        add_filter('wc_order_statuses', array($this, 'addToStatuses'));
        add_action('init', array($this, 'registerPostStatus'));
        add_filter('woocommerce_register_shop_order_post_statuses', array($this, 'addToHposStatuses'));
    }

    /**
     * @param array<string, string> $statuses
     * @return array<string, string>
     */
    public function addToStatuses($statuses)
    {
        if (!self::isEnabled() || !is_array($statuses)) {
            return $statuses;
        }

        $out = array();

        foreach ($statuses as $key => $label) {
            $out[$key] = $label;

            if ($key === 'wc-processing') {
                $out[self::KEY] = self::label();
            }
        }

        if (!isset($out[self::KEY])) {
            $out[self::KEY] = self::label();
        }

        return $out;
    }

    public function registerPostStatus()
    {
        if (!self::isEnabled()) {
            return;
        }

        register_post_status(self::KEY, array(
            'label'                     => self::label(),
            'public'                    => false,
            'exclude_from_search'       => false,
            'show_in_admin_all_list'    => true,
            'show_in_admin_status_list' => true,
            'label_count'               => _n_noop('آماده ارسال (%s)', 'آماده ارسال (%s)', 'wp-dorna'),
        ));
    }

    /**
     * HPOS registers order statuses from this list too.
     *
     * @param array<string, array<string, mixed>> $statuses
     * @return array<string, array<string, mixed>>
     */
    public function addToHposStatuses($statuses)
    {
        if (!self::isEnabled() || !is_array($statuses)) {
            return $statuses;
        }

        $statuses[self::KEY] = array(
            'label'                     => self::label(),
            'public'                    => false,
            'exclude_from_search'       => false,
            'show_in_admin_all_list'    => true,
            'show_in_admin_status_list' => true,
            'label_count'               => _n_noop('آماده ارسال (%s)', 'آماده ارسال (%s)', 'wp-dorna'),
        );

        return $statuses;
    }
}
