<?php
namespace WPDorna\Support { class Lock { public function acquire($name, $ttl) { return true; } public function release($name) {} } }
namespace WPDorna\Publish { class ProductPublisher { public static $quiet = false; } }
namespace WPDorna\Sync { class IncrementalSync { const LOCK = 'incremental'; } class FullSync { const LOCK = 'full'; } class ProductLinkReporter { const OPTION = 'reports'; const LOCK = 'links'; } class ProductWriter { const META_PRODUCT = '_dorna_product_id'; const META_DISCONNECTED = '_dorna_sync_disconnected'; const META_EXCLUDED_PRODUCTS = '_dorna_excluded_product_ids'; } }
namespace {
    define('MINUTE_IN_SECONDS', 60); define('DAY_IN_SECONDS', 86400);
    class WP_Error { public $code; public function __construct($code, $message) { $this->code = $code; } }
    class TestProduct { public $id; public $deleted = false; public $type; public $children; public $parent; public function __construct($id, $type = 'simple', $children = array(), $parent = 0) { $this->id = $id; $this->type = $type; $this->children = $children; $this->parent = $parent; } public function is_type($type) { return $type === $this->type; } public function get_children() { return $this->children; } public function get_parent_id() { return $this->parent; } public function delete($force) { if (!\WPDorna\Publish\ProductPublisher::$quiet) throw new \RuntimeException('Delete report was not suppressed'); $this->deleted = true; } }
    $meta = array(); $transients = array(); $options = array(); $products = array();
    function wp_json_encode($v) { return json_encode($v); }
    function get_post_meta($id, $key, $single) { global $meta; return $meta[$id][$key] ?? ''; }
    function update_post_meta($id, $key, $value) { global $meta; $meta[$id][$key] = $value; }
    function delete_post_meta($id, $key) { global $meta; unset($meta[$id][$key]); }
    function wc_get_product($id) { global $products; return isset($products[$id]) && !$products[$id]->deleted ? $products[$id] : false; }
    function get_transient($key) { global $transients; return $transients[$key] ?? false; }
    function set_transient($key, $value, $ttl) { global $transients; $transients[$key] = $value; }
    function get_option($key, $default = false) { global $options; return $options[$key] ?? $default; }
    function add_option($key, $value, $deprecated = '', $autoload = 'yes') { global $options; if (isset($options[$key])) return false; $options[$key] = $value; return true; }
    function update_option($key, $value, $autoload = false) { global $options; $options[$key] = $value; }
    require __DIR__ . '/../src/Sync/ProductLifecycle.php';
    $svc = new \WPDorna\Sync\ProductLifecycle(new \WPDorna\Support\Lock());
    $products[100] = new TestProduct(100); $meta[100]['_dorna_product_id'] = '45';
    $payload = array('mode' => 'disconnect', 'woo_product_id' => 100, 'subject' => array('type' => 'product', 'id' => 45));
    $result = $svc->execute($payload, 'cmd1');
    if (($result['mode'] ?? '') !== 'disconnect' || get_post_meta(100, '_dorna_product_id', true) !== '' || get_post_meta(100, '_dorna_sync_disconnected', true) !== '1' || !wc_get_product(100)) { throw new \RuntimeException('Disconnect failed'); }
    if (($svc->execute($payload, 'cmd1')['mode'] ?? '') !== 'disconnect') { throw new \RuntimeException('Disconnect retry failed'); }
    $products[101] = new TestProduct(101); $meta[101]['_dorna_product_id'] = '46';
    $payload = array('mode' => 'delete', 'woo_product_id' => 101, 'subject' => array('type' => 'product', 'id' => 46));
    if (($svc->execute($payload, 'cmd2')['mode'] ?? '') !== 'delete' || wc_get_product(101)) { throw new \RuntimeException('Delete failed'); }
    if (($svc->execute($payload, 'cmd2')['mode'] ?? '') !== 'delete') { throw new \RuntimeException('Delete retry failed'); }
    if (\WPDorna\Publish\ProductPublisher::$quiet) { throw new \RuntimeException('Delete report suppression was not restored'); }
    $products[102] = new TestProduct(102); $meta[102]['_dorna_product_id'] = '47'; $payload['woo_product_id'] = 102;
    if (!($svc->execute($payload, 'cmd3') instanceof WP_Error) || !wc_get_product(102)) { throw new \RuntimeException('Identity mismatch not rejected'); }
    $products[200] = new TestProduct(200, 'variable', array(201, 202)); $products[201] = new TestProduct(201, 'variation'); $products[202] = new TestProduct(202, 'variation');
    $meta[200]['_dorna_group_id'] = '50'; $meta[201]['_dorna_product_id'] = '51';
    $groupPayload = array('mode' => 'disconnect', 'woo_product_id' => 200, 'subject' => array('type' => 'group', 'id' => 50));
    $svc->execute($groupPayload, 'cmd4'); $svc->execute($groupPayload, 'cmd4');
    if (get_post_meta(201, '_dorna_sync_disconnected', true) !== '1' || get_post_meta(202, '_dorna_sync_disconnected', true) !== '' || !wc_get_product(200)) { throw new \RuntimeException('Group disconnect affected unrelated variation'); }
    $products[295] = new TestProduct(295, 'variable', array(296, 297));
    $products[296] = new TestProduct(296, 'variation', array(), 295); $products[297] = new TestProduct(297, 'variation', array(), 295);
    $meta[295]['_dorna_group_id'] = '1803'; $meta[296]['_dorna_product_id'] = '28482'; $meta[297]['_dorna_product_id'] = '99';
    $options['reports'] = array('old' => array('woo_product_id' => 295, 'woo_variation_id' => 296, 'dorna_product_id' => 11007), 'other' => array('woo_product_id' => 295, 'woo_variation_id' => 296, 'dorna_product_id' => 28482));
    $variationPayload = array('mode' => 'disconnect', 'woo_product_id' => 295, 'woo_variation_id' => 296, 'subject' => array('type' => 'product', 'id' => 11007));
    $result = $svc->execute($variationPayload, 'cmd5'); $retry = $svc->execute($variationPayload, 'cmd5');
    if (($result['outcome'] ?? '') !== 'different_link' || $retry !== $result || get_post_meta(296, '_dorna_product_id', true) !== '28482' || get_post_meta(295, '_dorna_group_id', true) !== '1803' || get_post_meta(297, '_dorna_product_id', true) !== '99' || get_post_meta(296, '_dorna_excluded_product_ids', true) !== array(11007) || isset($options['reports']['old']) || !isset($options['reports']['other'])) { throw new \RuntimeException('Stale variation disconnect changed another connection'); }
    $meta[297]['_dorna_product_name'] = 'Expected'; $variationPayload['woo_variation_id'] = 297; $variationPayload['subject']['id'] = 99;
    $matched = $svc->execute($variationPayload, 'cmd6');
    if (($matched['outcome'] ?? '') !== 'disconnected' || get_post_meta(297, '_dorna_product_id', true) !== '' || get_post_meta(297, '_dorna_excluded_product_ids', true) !== array(99) || get_post_meta(296, '_dorna_product_id', true) !== '28482') { throw new \RuntimeException('Matching variation was not disconnected safely'); }
    $meta[297]['_dorna_product_id'] = '99'; unset($meta[297]['_dorna_excluded_product_ids']);
    $svc->execute($variationPayload, 'cmd6');
    if (get_post_meta(297, '_dorna_product_id', true) !== '99' || get_post_meta(297, '_dorna_excluded_product_ids', true) !== '') { throw new \RuntimeException('A completed retry disturbed a later reconnect'); }
    $variationPayload['mode'] = 'delete';
    if (!($svc->execute($variationPayload, 'cmd7') instanceof WP_Error) || !wc_get_product(295) || !wc_get_product(297)) { throw new \RuntimeException('Variation deletion incorrectly removed its parent'); }
    echo "Product lifecycle tests passed\n";
}
