<?php
namespace WPDorna\Support {
    class Lock { public function acquire($name, $ttl) { return true; } public function release($name) {} }
}
namespace WPDorna\Api {
    class Client {
        const PRODUCT_BY_SKU_ENDPOINT = 'product-by-sku';
        public function get_data($endpoint) {
            if (strpos($endpoint, 'site/product-links/') === 0) { return array('links' => array(array('product_id' => 42, 'variation_id' => 15373, 'name' => 'Product', 'sku' => '4690'))); }
            return array('id' => 42, 'sku' => '4690', 'name' => 'Product', 'variant_group_id' => null, 'stock' => 1);
        }
    }
}
namespace WPDorna\Sync {
    class IncrementalSync { const LOCK = 'incremental'; }
    class FullSync { const LOCK = 'full'; }
    class ProductWriter {
        const META_PRODUCT = '_dorna_product_id';
        const META_DISCONNECTED = '_dorna_sync_disconnected';
        const META_EXCLUDED_PRODUCTS = '_dorna_excluded_product_ids';
        public function link_payload(\WC_Product $target, array $data, $group) { return array('dorna_product_id' => 42, 'woo_product_id' => 15362, 'woo_variation_id' => $target->get_id(), 'sku' => '4690'); }
        public function pending_invoice_product_ids() { return array(); }
        public function fill($product, $data, $currency, $stock) {}
    }
    class ProductLinkReporter {
        public $calls = array();
        public function relink($group, $links) { $this->calls[] = $links; return true; }
    }
}
namespace {
    define('MINUTE_IN_SECONDS', 60);
    class WP_Error {
        private $code; private $data;
        public function __construct($code, $message, $data = null) { $this->code = $code; $this->data = $data; }
        public function get_error_code() { return $this->code; }
        public function get_error_data() { return $this->data; }
    }
    class WC_Product {
        private $id; private $type;
        public function __construct($id, $type) { $this->id = $id; $this->type = $type; }
        public function get_id() { return $this->id; }
        public function is_type($type) { return $this->type === $type; }
        public function get_children() { return array(16899); }
        public function get_sku($context = '') { return '4690'; }
        public function get_status() { return 'publish'; }
        public function save() { global $saveCount; $saveCount++; }
    }
    $saveCount = 0;
    $oldLive = false;
    $cachedOld = false;
    $databaseFailure = false;
    $wpdb = new class {
        public $posts = 'wp_posts';
        public $last_error = '';
        public function prepare($sql, $id) { return $id; }
        public function get_var($query) { global $oldLive, $databaseFailure; $this->last_error = $databaseFailure ? 'DB error' : ''; return $oldLive ? 'publish' : null; }
    };
    function wc_get_product($id) { global $oldLive, $cachedOld; if ($id === 15373 && ($oldLive || $cachedOld)) { return new WC_Product($id, 'variation'); } if ($id === 15362) { return new WC_Product($id, 'variable'); } if ($id === 16899) { return new WC_Product($id, 'variation'); } return false; }
    function get_post_meta($id, $key, $single) { return $id === 16899 && $key === '_dorna_product_id' ? '42' : ''; }
    function update_post_meta($id, $key, $value) {}
    function get_woocommerce_currency() { return 'IRT'; }
    function __($text, $domain) { return $text; }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function wp_json_encode($value) { return json_encode($value); }
    function wp_hash($value, $scheme) { return hash('sha256', $value); }
    require __DIR__ . '/../src/Sync/SingleSync.php';
    $reporter = new \WPDorna\Sync\ProductLinkReporter();
    $sync = new \WPDorna\Sync\SingleSync(new \WPDorna\Api\Client(), new \WPDorna\Sync\ProductWriter(), $reporter, new \WPDorna\Support\Lock());
    $result = $sync->sync(15362);
    if (!is_wp_error($result) || $result->get_error_code() !== 'product_link_conflict' || $result->get_error_data()['moves'][0]['old_variation_id'] !== 15373 || $saveCount !== 0 || count($reporter->calls) !== 0) { fwrite(STDERR, "FAIL unconfirmed move\n"); exit(1); }
    $wrongToken = $sync->sync(15362, 'invalid-token');
    if (!is_wp_error($wrongToken) || $saveCount !== 0 || count($reporter->calls) !== 0) { fwrite(STDERR, "FAIL invalid confirmation token\n"); exit(1); }
    $oldLive = true;
    $live = $sync->sync(15362, $result->get_error_data()['confirmation']);
    if (!is_wp_error($live) || $live->get_error_code() !== 'previous_variation_exists' || $saveCount !== 0 || count($reporter->calls) !== 0) { fwrite(STDERR, "FAIL active previous variation must block move\n"); exit(1); }
    $oldLive = false;
    $databaseFailure = true;
    $failed = $sync->sync(15362, $result->get_error_data()['confirmation']);
    if (!is_wp_error($failed) || $failed->get_error_code() !== 'previous_variation_lookup_failed' || $saveCount !== 0 || count($reporter->calls) !== 0) { fwrite(STDERR, "FAIL database error must block move\n"); exit(1); }
    $databaseFailure = false;
    $cachedOld = true;
    $confirmed = $sync->sync(15362, $result->get_error_data()['confirmation']);
    if ($confirmed !== true || $reporter->calls[0][0]['old_woo_variation_id'] !== 15373 || $reporter->calls[0][0]['woo_variation_id'] !== 16899 || $saveCount !== 1) { fwrite(STDERR, "FAIL confirmed move\n"); exit(1); }
    echo "PASS database checks ignore stale cache and block live or unverified variations\n";
}
