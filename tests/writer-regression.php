<?php
namespace WPDorna\Support {
    class Logger { public function warning($message, $context = array()) {} public function error($message, $context = array()) {} }
    class Money {}
    class Sku {}
}
namespace {
    define('DAY_IN_SECONDS', 86400);
    class WC_Product { public function is_type($type) { return false; } }
    function wc_get_product($id) { return new WC_Product(); }
    function get_woocommerce_currency() { return 'IRR'; }
    function get_post_meta($id, $key, $single) { return $key === '_dorna_product_id' ? '99' : ''; }
    require __DIR__ . '/../src/Sync/ProductWriter.php';
    class WriterFixture extends \WPDorna\Sync\ProductWriter {
        public function sku_map() { return array('sku-1' => array(12)); }
        public function dorna_map() { return array(); }
        public function excluded_product_map(array $ids) { return array(); }
        public function pending_invoice_product_ids() { return array(); }
    }
    $writer = new WriterFixture(new \WPDorna\Support\Logger());
    $result = $writer->apply_batch(array('sku-1' => array('id' => 123, 'sku' => 'SKU-1', 'stock' => 4)));
    if ($result['updated'] !== 0 || count($result['links']) !== 0 || count($result['issues']) !== 1 || $result['issues'][0]['reason'] !== 'local_product_link' || $result['issues'][0]['existing_dorna_product_id'] !== 99) {
        fwrite(STDERR, "FAIL conflicting product must not be changed\n"); exit(1);
    }
    echo "PASS existing conflicting product is not updated and is reported\n";
}
