<?php

namespace WPDorna\Core;

/**
 * The token can be fixed in wp-config.php with define('WP_DORNA_API_KEY', '...'),
 * which wins over the stored value and keeps it out of the database.
 */
class Settings
{
    private function all()
    {
        $options = get_option(WP_DORNA_OPTION_NAME, array());

        return is_array($options) ? $options : array();
    }

    public function api_key()
    {
        if ($this->key_from_constant()) {
            return trim((string) WP_DORNA_API_KEY);
        }

        $options = $this->all();

        return isset($options['api_key']) ? trim((string) $options['api_key']) : '';
    }

    public function key_from_constant()
    {
        return defined('WP_DORNA_API_KEY') && trim((string) WP_DORNA_API_KEY) !== '';
    }

    public function has_key()
    {
        return $this->api_key() !== '';
    }

    /**
     * Last 4 characters only: enough to recognise the token, useless to steal.
     */
    public function masked_key()
    {
        $key = $this->api_key();

        return $key === '' ? '' : '••••••••' . substr($key, -4);
    }

    public function remove_data_on_uninstall()
    {
        $options = $this->all();

        return !empty($options['remove_data']);
    }

    public function set_api_key($api_key)
    {
        $options            = $this->all();
        $options['api_key'] = trim(sanitize_text_field((string) $api_key));

        update_option(WP_DORNA_OPTION_NAME, $options, false);
    }

    /**
     * The key Dorna uses to sign commands to this site. Issued at connect (or the first heartbeat for an
     * older connection) and never leaves the server except in the authenticated heartbeat response.
     */
    public function site_key()
    {
        $options = $this->all();

        return isset($options['site_key']) ? trim((string) $options['site_key']) : '';
    }

    public function has_site_key()
    {
        return $this->site_key() !== '';
    }

    public function set_site_key($key)
    {
        $key = trim((string) $key);

        if ($key === '') {
            return;
        }

        $options             = $this->all();
        $options['site_key'] = $key;

        update_option(WP_DORNA_OPTION_NAME, $options, false);
    }

    /** @return string[] what this plugin supports, sent in the heartbeat and shown by Dorna. */
    public function api_features()
    {
        $options = $this->all();

        return isset($options['api_features']) && is_array($options['api_features']) ? $options['api_features'] : array();
    }

    /** @param string[] $features */
    public function set_api_features(array $features)
    {
        $options                 = $this->all();
        $options['api_features'] = array_values(array_filter(array_map('strval', $features)));

        update_option(WP_DORNA_OPTION_NAME, $options, false);
    }

    /** @return string[] Features enabled for this connected Dorna business. */
    public function enabled_features()
    {
        $options = $this->all();

        return isset($options['enabled_features']) && is_array($options['enabled_features'])
            ? array_values(array_filter(array_map('strval', $options['enabled_features'])))
            : array();
    }

    /** @param string[] $features */
    public function set_enabled_features(array $features)
    {
        $options = $this->all();
        $options['enabled_features'] = array_values(array_intersect(
            array_map('strval', $features),
            array('site_product_publishing', 'site_orders')
        ));
        update_option(WP_DORNA_OPTION_NAME, $options, false);
    }

    public function feature_enabled($feature)
    {
        // An absent setting means an older Dorna server that predates feature negotiation.
        $options = $this->all();
        if (!array_key_exists('enabled_features', $options)) {
            return true;
        }

        return in_array((string) $feature, $this->enabled_features(), true);
    }

    public function ready_status_enabled()
    {
        $options = $this->all();

        return !isset($options['ready_status']) || !empty($options['ready_status']);
    }

    public function set_ready_status($enabled)
    {
        $options                = $this->all();
        $options['ready_status'] = $enabled ? 1 : 0;

        update_option(WP_DORNA_OPTION_NAME, $options, false);
    }

    /** URL of the command endpoint; ?rest_route= is kept for sites without pretty permalinks. */
    public function command_url()
    {
        return rest_url('wp-dorna/v1/command');
    }

    /** What the site tells Dorna it can do. */
    public function capabilities()
    {
        return array('ping', 'product.publish', 'product.publish_status', 'product.tags', 'product.stock', 'product.lifecycle', 'product.lifecycle.variation', 'product.details', 'product.preview', 'media.upload', 'product.status', 'product.sync', 'order.apply', 'order.status');
    }

    public function clear_api_key()
    {
        $options            = $this->all();
        $options['api_key'] = '';
        $options['site_key'] = '';
        $options['api_features'] = array();

        update_option(WP_DORNA_OPTION_NAME, $options, false);
    }

    /**
     * Scheduled full sync: off | nightly | weekly, at an hour of the site's day.
     */
    public function schedule()
    {
        $options  = $this->all();
        $schedule = isset($options['schedule']) && is_array($options['schedule']) ? $options['schedule'] : array();

        return array(
            'mode'     => isset($schedule['mode']) && in_array($schedule['mode'], \WPDorna\Support\SchedulePlan::MODES, true) ? $schedule['mode'] : 'off',
            'hour'     => isset($schedule['hour']) ? max(0, min(23, (int) $schedule['hour'])) : 3,
            'weekday'  => isset($schedule['weekday']) ? max(0, min(6, (int) $schedule['weekday'])) : 6,
            'next_due' => isset($schedule['next_due']) ? (string) $schedule['next_due'] : '',
        );
    }

    public function save_schedule(array $schedule)
    {
        $options             = $this->all();
        $options['schedule'] = array_merge($this->schedule(), $schedule);

        update_option(WP_DORNA_OPTION_NAME, $options, false);
    }

    /**
     * An empty token field keeps the stored one (the field is never pre-filled).
     */
    public function save($api_key, $remove_data)
    {
        $options = $this->all();
        $api_key = trim(sanitize_text_field((string) $api_key));

        if ($api_key !== '') {
            $options['api_key'] = $api_key;
        }

        $options['remove_data'] = $remove_data ? 1 : 0;

        update_option(WP_DORNA_OPTION_NAME, $options, false);
    }
}
