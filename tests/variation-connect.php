<?php
/** Standalone checks for confirmed variation connections. */
namespace WPDorna\Api {
    class Client {
        const PRODUCT_BY_SKU_ENDPOINT = 'product-by-sku';
        public $data = array('id' => 20, 'name' => 'Red shirt', 'sku' => 'RED', 'variant_group_id' => 10, 'stock' => 5, 'sale_price' => 100);
        public $remote = array('links' => array());
        public function get_data($endpoint) {
            if (strpos($endpoint, 'site/product-links/') === 0) { return $this->remote; }
            if (strpos($endpoint, 'site/products-search?') === 0) { return array('products' => array($this->data)); }
            return $this->data;
        }
    }
}
namespace WPDorna\Support {
    class Lock { public function acquire($name, $time) { return true; } public function release($name) {} }
}
namespace WPDorna\Sync {
    class IncrementalSync { const LOCK = 'products'; }
    class FullSync { const LOCK = 'full_sync'; }
    class ProductWriter {
        const META_PRODUCT = '_dorna_product_id';
        const META_DISCONNECTED = '_dorna_sync_disconnected';
        const META_EXCLUDED_PRODUCTS = '_dorna_excluded_product_ids';
        public $held = array(); public $stockWritten = null;
        public function pending_invoice_product_ids() { return $this->held; }
        public function fill($product, $data, $currency, $stock) { $this->stockWritten = $stock; }
        public function link_payload($product, $data, $group) { return array('woo_product_id' => 1, 'woo_variation_id' => $product->is_type('variation') ? 2 : null, 'dorna_product_id' => $data['id']); }
    }
    class ProductLinkReporter {
        public $fail = false; public $calls = 0; public $last = array();
        public function connect_variation($link) { $this->last = $link; $this->calls++; return $this->fail ? new \WP_Error('conflict', 'conflict') : true; }
    }
}
namespace {
    define('MINUTE_IN_SECONDS', 60);
    class WP_Error {
        private $code; public function __construct($code, $message) { $this->code = $code; }
        public function get_error_code() { return $this->code; }
    }
    class FakeVariation {
        public $sku = ''; public $saved = false; public $duplicate = false; public $type = 'variation';
        public function is_type($type) { return $type === $this->type; }
        public function get_parent_id() { return 1; }
        public function set_sku($sku) { if ($this->duplicate) { throw new \Exception('duplicate'); } $this->sku = $sku; }
        public function save() { $this->saved = true; }
    }
    function __($text, $domain = '') { return $text; }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function wc_get_product($id) { global $variation; return in_array($id, array(1, 2), true) ? $variation : false; }
    function get_post_meta($id, $key, $single) { global $meta; return $meta[$id][$key] ?? ''; }
    function delete_post_meta($id, $key) { global $meta; unset($meta[$id][$key]); }
    function update_post_meta($id, $key, $value) { global $meta; $meta[$id][$key] = $value; }
    function get_woocommerce_currency() { return 'IRR'; }
    require __DIR__ . '/../src/Sync/VariationConnect.php';
    $fails = 0;
    function check_connect($name, $ok) { global $fails; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fails++; } }
    $meta = array(); $variation = new FakeVariation(); $client = new \WPDorna\Api\Client(); $writer = new \WPDorna\Sync\ProductWriter(); $reporter = new \WPDorna\Sync\ProductLinkReporter();
    $service = new \WPDorna\Sync\VariationConnect($client, $writer, $reporter, new \WPDorna\Support\Lock());
    $result = $service->connect(1, 2, 21, 'RED');
    check_connect('changed search result is rejected before reporting', is_wp_error($result) && $reporter->calls === 0);
    $variation->duplicate = true; $result = $service->connect(1, 2, 20, 'RED');
    check_connect('duplicate Woo SKU is rejected before reporting', is_wp_error($result) && $reporter->calls === 0);
    $variation->duplicate = false; $client->remote = array('links' => array(array('group_id' => 11))); $result = $service->connect(1, 2, 20, 'RED');
    check_connect('other remote group is rejected before reporting', is_wp_error($result) && $reporter->calls === 0);
    $client->remote = array('links' => array()); $reporter->fail = true; $result = $service->connect(1, 2, 20, 'RED');
    check_connect('remote conflict does not persist a SKU or mapping', is_wp_error($result) && !$variation->saved && !isset($meta[2]));
    $meta[2]['_dorna_excluded_product_ids'] = array(20, 30);
    $reporter->fail = false; $writer->held = array(2 => true); $result = $service->connect(1, 2, 20, 'RED');
    check_connect('confirmed connection persists mapping and preserves held stock', is_array($result) && $result['stock_held'] && $variation->saved && $meta[2]['_dorna_product_id'] === 20 && $writer->stockWritten === false);
    check_connect('explicit reconnect clears only the selected exclusion', $meta[2]['_dorna_excluded_product_ids'] === array(30));
    $meta = array(); $variation = new FakeVariation(); $variation->type = 'simple'; $writer->held = array();
    $client->remote = array('links' => array());
    $result = $service->connect(1, 0, 20, 'RED');
    check_connect('simple product connects with no variation ID', is_array($result) && $variation->saved && $meta[1]['_dorna_product_id'] === 20 && $reporter->last['woo_variation_id'] === null && !isset($meta[1]['_dorna_group_id']));
    $result = $service->connect(1, 0, 20, 'RED');
    check_connect('already linked simple product is not silently replaced', is_wp_error($result) && $result->get_error_code() === 'already_linked');
    exit($fails ? 1 : 0);
}
