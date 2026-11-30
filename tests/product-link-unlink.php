<?php
/** Standalone tests for unlink acknowledgement and queued link cleanup. */
namespace WPDorna\Api {
    class Client {
        public $response = array('unlinked' => true);
        public function post_data($endpoint, array $data) { return $this->response; }
    }
}
namespace WPDorna\Support {
    class Lock {
        public function acquire($name, $duration) { return true; }
        public function release($name) {}
    }
}
namespace {
    define('MINUTE_IN_SECONDS', 60);
    class WP_Error {
        public function __construct($code, $message) {}
    }
    function __($text, $domain = '') { return $text; }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function get_option($name, $default = false) { global $options; return $options[$name] ?? $default; }
    function update_option($name, $value, $autoload = null) { global $options; $options[$name] = $value; return true; }
    require __DIR__ . '/../src/Sync/ProductLinkReporter.php';
    $fails = 0;
    function check_queue($name, $ok) { global $fails; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fails++; } }
    $options = array(\WPDorna\Sync\ProductLinkReporter::OPTION => array(
        '20:1:2' => array('dorna_product_id' => 20, 'woo_product_id' => 1, 'woo_variation_id' => 2),
        '30:1:3' => array('dorna_product_id' => 30, 'woo_product_id' => 1, 'woo_variation_id' => 3),
    ));
    $client = new \WPDorna\Api\Client();
    $reporter = new \WPDorna\Sync\ProductLinkReporter($client, new \WPDorna\Support\Lock());
    $client->response = array('ok' => true);
    $result = $reporter->unlink_variation(1, 2, 20);
    check_queue('unconfirmed response preserves queued links', is_wp_error($result) && $reporter->pending_count() === 2);
    $client->response = array('unlinked' => true);
    $result = $reporter->unlink_variation(1, 2, 20);
    $remaining = get_option(\WPDorna\Sync\ProductLinkReporter::OPTION);
    check_queue('confirmed unlink removes only selected variation reports', $result === true && count($remaining) === 1 && isset($remaining['30:1:3']));
    $link = array('woo_product_id' => 1, 'woo_variation_id' => 3, 'dorna_product_id' => 30);
    $client->response = array('ok' => true, 'matched' => 0, 'conflicts' => 1);
    $result = $reporter->connect_variation($link);
    check_queue('rejected connection is not treated as success', is_wp_error($result) && $reporter->pending_count() === 1);
    $client->response = array('matched' => 1, 'conflicts' => 0, 'ignored' => 0);
    $result = $reporter->connect_variation($link);
    check_queue('confirmed connection clears stale queued reports', $result === true && $reporter->pending_count() === 0);
    exit($fails ? 1 : 0);
}
