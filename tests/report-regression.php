<?php
namespace WPDorna\Api { class Client { public $response; public function post_data($path, $data) { return $this->response; } } }
namespace WPDorna\Support { class Lock { public function acquire($name, $ttl) { return true; } public function release($name) {} } }
namespace {
    define('MINUTE_IN_SECONDS', 60);
    class WP_Error { private $message; public function __construct($code, $message) { $this->message = $message; } public function get_error_message() { return $this->message; } }
    function __($text, $domain) { return $text; }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function get_option($key, $default = false) { global $options; return $options[$key] ?? $default; }
    function update_option($key, $value, $autoload = null) { global $options; $options[$key] = $value; }
    require __DIR__ . '/../src/Sync/ProductLinkReporter.php';
    $client = new \WPDorna\Api\Client();
    $reporter = new \WPDorna\Sync\ProductLinkReporter($client, new \WPDorna\Support\Lock());
    $client->response = array('matched' => 1, 'ignored' => 1, 'conflicts' => 0, 'rejected' => array(array('index' => 1, 'reason' => 'product_or_sku')));
    $result = $reporter->report(array(array('dorna_product_id' => 1, 'woo_product_id' => 11, 'sku' => 'GOOD'), array('dorna_product_id' => 2, 'woo_product_id' => 22, 'sku' => 'BAD')));
    if (!is_wp_error($result) || strpos($result->get_error_message(), 'BAD') === false || $reporter->pending_count() !== 0 || count($reporter->issues()) !== 1) { fwrite(STDERR, "FAIL partial rejection\n"); exit(1); }
    $client->response = array('matched' => 1, 'ignored' => 0, 'conflicts' => 0);
    if ($reporter->report(array(array('dorna_product_id' => 2, 'woo_product_id' => 22, 'sku' => 'BAD'))) !== true || count($reporter->issues()) !== 0) { fwrite(STDERR, "FAIL retry clears issue\n"); exit(1); }
    $client->response = array('matched' => 0, 'ignored' => 0, 'conflicts' => 1, 'rejected' => array(array('index' => 0, 'reason' => 'existing_link')));
    if ($reporter->report(array(array('dorna_product_id' => 2, 'woo_product_id' => 22, 'sku' => 'BAD')), true) !== true || count($reporter->issues()) !== 1) { fwrite(STDERR, "FAIL full sync continues\n"); exit(1); }
    $client->response = array('unlinked' => true);
    if ($reporter->unlink_variation(22, 0, 2) !== true || count($reporter->issues()) !== 0) { fwrite(STDERR, "FAIL unlink clears issue\n"); exit(1); }
    $client->response = array('matched' => 0, 'conflicts' => 1, 'ignored' => 0);
    if (!is_wp_error($reporter->report(array(array('dorna_product_id' => 2, 'woo_product_id' => 22, 'sku' => 'BAD')), true)) || $reporter->pending_count() !== 1) { fwrite(STDERR, "FAIL old server preserves queue\n"); exit(1); }
    $a = array('dorna_product_id' => 3, 'woo_product_id' => 33, 'sku' => 'A');
    $b = array('dorna_product_id' => 4, 'woo_product_id' => 44, 'sku' => 'B');
    $client->response = array('matched' => 1, 'conflicts' => 1, 'ignored' => 0, 'rejected' => array(array('index' => 1, 'reason' => 'product_link', 'existing_woo_product_id' => 555, 'existing_woo_variation_id' => 556)));
    $approved = $reporter->confirm_matches(array($a, $b));
    if (!is_array($approved) || empty($approved['3:33:0']) || isset($approved['4:44:0']) || count($reporter->issues()) !== 1 || $reporter->issues()['4:44:0']['existing_woo_product_id'] !== 555 || strpos($reporter::describe_issue($reporter->issues()['4:44:0']), '556') === false) { fwrite(STDERR, "FAIL confirm mixed matches\n"); exit(1); }
    $client->response = new WP_Error('network', 'Unavailable');
    if (!is_wp_error($reporter->confirm_matches(array($a)))) { fwrite(STDERR, "FAIL network is not approved\n"); exit(1); }
    $client->response = array('matched' => 2, 'conflicts' => 1, 'ignored' => 0, 'rejected' => array(array('index' => 1, 'reason' => 'existing_link')));
    if (!is_wp_error($reporter->confirm_matches(array($a, $b)))) { fwrite(STDERR, "FAIL inconsistent response\n"); exit(1); }
    echo "PASS partial rejection, retry, confirmation and error handling\n";
}
