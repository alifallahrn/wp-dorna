<?php
namespace WPDorna\Support {
    class Logger { public function warning($message, $context = array()) {} public function error($message, $context = array()) {} }
    class Money {}
    class Sku {}
}
namespace {
    define('DAY_IN_SECONDS', 86400);
    $writes = array();
    class WC_Product {
        public $id;
        public function __construct($id) { $this->id = $id; }
        public function is_type($type) { return false; }
        public function get_changes() { return array('stock' => true); }
        public function save() { global $writes; $writes[] = $this->id; }
    }
    function wc_get_product($id) { return new WC_Product($id); }
    function get_woocommerce_currency() { return 'IRR'; }
    function get_post_meta($id, $key, $single) { return ''; }
    function update_post_meta($id, $key, $value) { global $writes; $writes[] = 'meta:' . $id; }
    require __DIR__ . '/../src/Sync/ProductWriter.php';
    class PreflightWriterFixture extends \WPDorna\Sync\ProductWriter {
        public function sku_map() { return array('a' => array(11), 'b' => array(22)); }
        public function dorna_map() { return array(); }
        public function excluded_product_map(array $ids) { return array(); }
        public function pending_invoice_product_ids() { return array(); }
        public function link_payload(\WC_Product $product, array $data, $groupId) { return array('dorna_product_id' => $data['id'], 'woo_product_id' => $product->id, 'woo_variation_id' => null, 'sku' => $data['sku']); }
        public function fill(\WC_Product $product, array $data, $currency, $with_stock = true) {}
    }
    $writer = new PreflightWriterFixture(new \WPDorna\Support\Logger());
    $items = array('a' => array('id' => 1, 'sku' => 'A'), 'b' => array('id' => 2, 'sku' => 'B'));
    $preview = $writer->apply_batch($items, array(), null, true);
    if (count($preview['links']) !== 2 || $writes !== array()) { fwrite(STDERR, "FAIL preview wrote to store\n"); exit(1); }
    $result = $writer->apply_batch($items, array(), array('1:11:0' => true));
    if ($result['updated'] !== 1 || $writes !== array('meta:11', 11)) { fwrite(STDERR, "FAIL only confirmed item may change\n"); exit(1); }
    echo "PASS preview is read only and only confirmed item changes\n";
}
