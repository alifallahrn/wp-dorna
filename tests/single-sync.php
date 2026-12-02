<?php
/** Standalone regression checks for selection of variations in manual sync. */
namespace WPDorna\Api {
    class Client {
        const PRODUCT_BY_SKU_ENDPOINT = 'product-by-sku';
        public $requests = array();
        public $products = array();
        public function get_data($endpoint) {
            $this->requests[] = $endpoint;
            if (strpos($endpoint, 'site/product-links/') === 0) { return array('links' => array()); }
            return $this->products[basename($endpoint)] ?? new \WP_Error('missing', 'missing');
        }
    }
}
namespace WPDorna\Support {
    class Lock {
        public function acquire($name, $timeout) { return true; }
        public function release($name) {}
    }
}
namespace WPDorna\Sync {
    class IncrementalSync { const LOCK = 'products'; }
    class FullSync { const LOCK = 'full_sync'; }
    class ProductWriter {
        const META_PRODUCT = '_dorna_product_id';
        const META_DISCONNECTED = '_dorna_sync_disconnected';
        const META_EXCLUDED_PRODUCTS = '_dorna_excluded_product_ids';
        public $filled = array();
        public function pending_invoice_product_ids() { return array(); }
        public function fill($product, $data, $currency, $stock) { $this->filled[] = $product->get_id(); }
        public function link_payload($product, $data, $group) { return array('dorna_product_id' => $data['id'], 'woo_product_id' => $product->get_parent_id(), 'woo_variation_id' => $product->get_id()); }
    }
    class ProductLinkReporter {
        public $links = array(); public $fail = false;
        public function report($links) { $this->links = $links; return $this->fail ? new \WP_Error('report_failed', 'failed') : true; }
        public function relink($group, $links) { $this->links = $links; return true; }
    }
}
namespace {
    define('MINUTE_IN_SECONDS', 60);
    class WP_Error {
        private $code; private $message; private $data;
        public function __construct($code, $message, $data = null) { $this->code = $code; $this->message = $message; $this->data = $data; }
        public function get_error_code() { return $this->code; }
        public function get_error_data() { return $this->data; }
    }
    class FakeProduct {
        private $id; private $sku; private $type; private $children; private $parent;
        public function __construct($id, $sku, $type, $children = array(), $parent = 0) { $this->id = $id; $this->sku = $sku; $this->type = $type; $this->children = $children; $this->parent = $parent; }
        public function get_id() { return $this->id; }
        public function get_sku($context = 'view') { return $context === 'view' && $this->type === 'variation' && $this->sku === '' ? 'PARENT-SKU' : $this->sku; }
        public function is_type($type) { return $this->type === $type; }
        public function get_children() { return $this->children; }
        public function get_parent_id() { return $this->parent; }
        public function save() {}
    }
    function __($text, $domain = '') { return $text; }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function wc_get_product($id) { global $products; return $products[$id] ?? false; }
    function get_post_meta($id, $key, $single) { global $meta; return $meta[$id][$key] ?? ''; }
    function update_post_meta($id, $key, $value) { global $meta; $meta[$id][$key] = $value; }
    function delete_post_meta($id, $key) { global $meta; unset($meta[$id][$key]); }
    function get_woocommerce_currency() { return 'IRR'; }
    function wp_json_encode($value) { return json_encode($value); }
    function wp_hash($value, $scheme) { return hash('sha256', $value); }
    require __DIR__ . '/../src/Sync/SingleSync.php';
    $failures = 0;
    function check_sync($message, $ok) { global $failures; echo ($ok ? 'PASS ' : 'FAIL ') . $message . "\n"; if (!$ok) { $failures++; } }
    $products = array(); $meta = array(); $ids = range(2, 13);
    $products[1] = new FakeProduct(1, 'PARENT-SKU', 'variable', $ids);
    $client = new \WPDorna\Api\Client();
    foreach ($ids as $i => $id) {
        $sku = $i < 4 ? 'CHILD-' . $id : '';
        $products[$id] = new FakeProduct($id, $sku, 'variation', array(), 1);
        if ($sku !== '') { $client->products[$sku] = array('id' => 100 + $id, 'sku' => $sku, 'variant_group_id' => 42); }
    }
    $writer = new \WPDorna\Sync\ProductWriter(); $reporter = new \WPDorna\Sync\ProductLinkReporter();
    $service = new \WPDorna\Sync\SingleSync($client, $writer, $reporter, new \WPDorna\Support\Lock());
    $result = $service->sync(1);
    check_sync('four of twelve variations sync even when parent has a SKU', $result === true && $writer->filled === array(2, 3, 4, 5) && count($reporter->links) === 4);
    check_sync('blank variations are not looked up, updated or linked', count($client->requests) === 5 && !isset($meta[6]['_dorna_product_id']) && !in_array('product-by-sku/PARENT-SKU', $client->requests, true));
    check_sync('summary reports the number of processed variations', $service->last_summary()['updated'] === 4 && $service->last_summary()['stock_held'] === 0);
    $meta[2]['_dorna_excluded_product_ids'] = array(102); $before = count($writer->filled); $result = $service->sync(1);
    check_sync('manual sync refuses to reconnect an excluded product', is_wp_error($result) && $result->get_error_code() === 'disconnected' && count($writer->filled) === $before);
    unset($meta[2]['_dorna_excluded_product_ids']);
    $reporter->fail = true; $result = $service->sync(1);
    check_sync('reporting failure retains the count of already saved variations', is_wp_error($result) && $service->last_summary()['updated'] === 4);
    $reporter->fail = false;
    foreach ($ids as $id) { $products[$id] = new FakeProduct($id, '', 'variation', array(), 1); }
    $client->requests = array(); $result = $service->sync(1);
    check_sync('all blank variations return an actionable error before requests', is_wp_error($result) && $result->get_error_code() === 'no_sku' && !$client->requests);
    $products[20] = new FakeProduct(20, '', 'simple'); $result = $service->sync(20);
    check_sync('simple product with blank SKU is rejected', is_wp_error($result) && $result->get_error_code() === 'no_sku');
    $products[2] = new FakeProduct(2, 'CHILD-2', 'variation', array(), 1);
    $meta[1]['_dorna_group_id'] = 10; $meta[3]['_dorna_product_id'] = 333;
    $result = $service->sync(1);
    check_sync('group change refuses to abandon a linked variation without SKU', is_wp_error($result) && $result->get_error_code() === 'linked_variation_skipped');
    exit($failures ? 1 : 0);
}
