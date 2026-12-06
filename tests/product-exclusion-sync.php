<?php
namespace WPDorna\Support { class Logger { public function warning($message, $data = array()) {} public function error($message, $data = array()) {} } }
namespace {
    define('DAY_IN_SECONDS', 86400);
    class WC_Product {}
    class FakeProduct extends WC_Product { public function is_type($type) { return $type === 'variation'; } public function get_parent_id() { return 295; } public function get_changes() { return array(); } public function save() {} }
    class FakeDb { public $postmeta = 'wp_postmeta'; public function prepare($query, $args) { if ($args !== array('_dorna_excluded_product_ids', 296)) throw new \RuntimeException('Unexpected meta query'); return $query; } public function get_results($query) { return array((object) array('post_id' => 296, 'meta_value' => serialize(array(11007, 777)))); } }
    function maybe_unserialize($value) { return unserialize($value); }
    function get_woocommerce_currency() { return 'IRT'; }
    function wc_get_product($id) { return $id === 296 ? new FakeProduct() : false; }
    function get_post_meta($id, $key, $single) { return $key === '_dorna_product_id' ? '28482' : ''; }
    function update_post_meta($id, $key, $value) { throw new \RuntimeException('Unexpected change to another identity'); }
    require __DIR__ . '/../src/Sync/ProductWriter.php';
    $wpdb = new FakeDb();
    $map = (new \WPDorna\Sync\ProductWriter(new \WPDorna\Support\Logger()))->excluded_product_map(array(296));
    if (empty($map[296][11007]) || empty($map[296][777])) { throw new \RuntimeException('Stored exclusions were not read'); }
    class TestWriter extends \WPDorna\Sync\ProductWriter {
        public $writes = 0;
        public function sku_map() { return array('1015' => array(296)); }
        public function dorna_map() { return array(28482 => array(296)); }
        public function excluded_product_map(array $postIds) { return array(296 => array(11007 => true)); }
        public function pending_invoice_product_ids() { return array(); }
        public function fill(\WC_Product $product, array $data, $currency, $with_stock = true) { $this->writes++; }
        public function link_payload(\WC_Product $product, array $data, $groupId) { return array('dorna_product_id' => $data['id']); }
    }
    $writer = new TestWriter(new \WPDorna\Support\Logger());
    $excluded = $writer->apply_batch(array('1015' => array('id' => 11007, 'sku' => '1015')));
    if ($excluded['missing'] !== 1 || $writer->writes !== 0 || $excluded['links'] !== array()) { throw new \RuntimeException('Excluded product was matched by SKU'); }
    $other = $writer->apply_batch(array('2241' => array('id' => 28482, 'sku' => '2241')));
    if ($writer->writes !== 1 || ($other['links'][0]['dorna_product_id'] ?? 0) !== 28482) { throw new \RuntimeException('Another product connection was disturbed'); }
    echo "Product exclusion sync tests passed\n";
}
