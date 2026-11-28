<?php

namespace WPDorna\Support;

/**
 * Database-backed lock with atomic stale-lock takeover and owner-safe release.
 */
class Lock
{
    private $owned = array();

    public function acquire($name, $ttl)
    {
        $key = 'wp_dorna_lock_' . $name;
        $now = time();
        $token = $now . ':' . wp_generate_uuid4();

        if (add_option($key, $token, '', 'no')) {
            $this->owned[$key] = $token;

            return true;
        }

        $current = get_option($key);
        $started = $this->started_at($current);

        if (!$started || ($now - $started) <= $ttl) {
            return false;
        }

        global $wpdb;

        // Compare-and-swap: only one contender can replace the exact stale value it read.
        $replaced = $wpdb->update(
            $wpdb->options,
            array('option_value' => $token),
            array('option_name' => $key, 'option_value' => maybe_serialize($current)),
            array('%s'),
            array('%s', '%s')
        );

        if ($replaced !== 1) {
            return false;
        }

        $this->forget_option_cache($key);
        $this->owned[$key] = $token;

        return true;
    }

    public function release($name)
    {
        $key = 'wp_dorna_lock_' . $name;

        if (!isset($this->owned[$key])) {
            return;
        }

        global $wpdb;

        // A stale owner must not delete a lock that another request has since acquired.
        $wpdb->delete(
            $wpdb->options,
            array('option_name' => $key, 'option_value' => $this->owned[$key]),
            array('%s', '%s')
        );

        unset($this->owned[$key]);
        $this->forget_option_cache($key);
    }

    private function started_at($value)
    {
        if (is_numeric($value)) {
            return (int) $value;
        }

        if (is_string($value) && preg_match('/^(\d+):[0-9a-f-]{36}$/i', $value, $matches)) {
            return (int) $matches[1];
        }

        return 0;
    }

    private function forget_option_cache($key)
    {
        wp_cache_delete($key, 'options');
        wp_cache_delete('notoptions', 'options');
    }
}
