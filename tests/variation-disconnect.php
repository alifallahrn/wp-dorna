<?php
/** Standalone tests for safe variation disconnect and failure handling. */
namespace WPDorna\Support {
    class Lock {
        public function acquire($name, $timeout) { return true; }
        public function release($name) {}
    }
}
namespace WPDorna\Sync {
    class IncrementalSync { const LOCK = 'products'; }
    class FullSync { const LOCK = 'full_sync'; }
    class ProductWriter { const META_PRODUCT = '_dorna_product_id'; }
    class ProductLinkReporter {
        public $fail = false;
        public $calls = array();
        public function unlink_variation($parent, $variation, $dorna) {
            $this->calls[] = array($parent, $variation, $dorna);
            return $this->fail ? new \WP_Error('failed', 'failed') : true;
        }
    }
}
namespace {
    define('MINUTE_IN_SECONDS', 60);
    class WP_Error {
        private $code;
        public function __construct($code, $message) { $this->code = $code; }
        public function get_error_code() { return $this->code; }
    }
    class FakeProduct {
        public $sku; private $id; private $type; private $parent; private $children;
        public function __construct($id, $type, $sku = '', $parent = 0, $children = array()) { $this->id = $id; $this->type = $type; $this->sku = $sku; $this->parent = $parent; $this->children = $children; }
        public function is_type($type) { return $this->type === $type; }
        public function get_parent_id() { return $this->parent; }
        public function get_children() { return $this->children; }
        public function set_sku($sku) { $this->sku = $sku; }
        public function save() {}
    }
    function __($text, $domain = '') { return $text; }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function wc_get_product($id) { global $products; return $products[$id] ?? false; }
    function get_post_meta($id, $key, $single) { global $meta; return $meta[$id][$key] ?? ''; }
    function delete_post_meta($id, $key) { global $meta; unset($meta[$id][$key]); }
    require __DIR__ . '/../src/Sync/VariationDisconnect.php';
    $fails = 0;
    function check_disconnect($name, $condition) { global $fails; echo ($condition ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$condition) { $fails++; } }
    $products = array(1 => new FakeProduct(1, 'variable', '', 0, array(2, 3)), 2 => new FakeProduct(2, 'variation', 'RED', 1), 3 => new FakeProduct(3, 'variation', 'BLUE', 1));
    $meta = array(1 => array('_dorna_group_id' => 10), 2 => array('_dorna_product_id' => 20, '_dorna_group_id' => 10), 3 => array('_dorna_product_id' => 30));
    $reporter = new \WPDorna\Sync\ProductLinkReporter();
    $service = new \WPDorna\Sync\VariationDisconnect($reporter, new \WPDorna\Support\Lock());
    $reporter->fail = true; $result = $service->disconnect(1, 2, 20);
    check_disconnect('remote failure keeps the SKU and local mapping', is_wp_error($result) && $products[2]->sku === 'RED' && $meta[2]['_dorna_product_id'] === 20);
    $reporter->fail = false; $result = $service->disconnect(1, 2, 999);
    check_disconnect('stale confirmation cannot remove another link', is_wp_error($result) && $result->get_error_code() === 'link_changed' && count($reporter->calls) === 1);
    $result = $service->disconnect(1, 2, 20);
    check_disconnect('disconnect removes only the selected SKU and mapping', $result === true && $products[2]->sku === '' && !isset($meta[2]['_dorna_product_id']) && $products[3]->sku === 'BLUE' && $meta[3]['_dorna_product_id'] === 30);
    check_disconnect('parent group remains while another model is linked', $meta[1]['_dorna_group_id'] === 10);
    $result = $service->disconnect(1, 3, 30);
    check_disconnect('last unlink clears the parent group', $result === true && !isset($meta[1]['_dorna_group_id']));
    $products[4] = new FakeProduct(4, 'simple', 'SIMPLE');
    $meta[4] = array('_dorna_product_id' => 40, '_dorna_product_name' => 'Simple');
    $result = $service->disconnect(4, 0, 40);
    check_disconnect('simple product disconnect clears its SKU and mapping', $result === true && $products[4]->sku === '' && !isset($meta[4]['_dorna_product_id']) && end($reporter->calls) === array(4, 0, 40));
    exit($fails ? 1 : 0);
}
