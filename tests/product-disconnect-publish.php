<?php
namespace WPDorna\Sync { class ProductWriter { const META_DISCONNECTED = '_dorna_sync_disconnected'; const META_EXCLUDED_PRODUCTS = '_dorna_excluded_product_ids'; } }
namespace {
    class WP_Error { private $code; public function __construct($code, $message) { $this->code = $code; } public function get_error_code() { return $this->code; } }
    class FakeProduct { public function get_id() { return 77; } }
    function wc_get_product_id_by_sku($sku) { return $sku === 'DETACHED' ? 77 : 0; }
    function wc_get_product($id) { return $id === 77 ? new FakeProduct() : false; }
    function get_post_meta($id, $key, $single) { return $id === 77 && $key === '_dorna_sync_disconnected' ? '1' : ''; }
    function get_posts($args) { return array(); }
    require __DIR__ . '/../src/Publish/ProductPublisher.php';
    $class = new \ReflectionClass(\WPDorna\Publish\ProductPublisher::class);
    $publisher = $class->newInstanceWithoutConstructor();
    foreach (array('publishSimple', 'publishVariable') as $method) {
        $call = $class->getMethod($method); $call->setAccessible(true);
        $result = $call->invoke($publisher, array(), 'Product', array(array('sku' => 'DETACHED')), 10, 'draft');
        if (!($result instanceof WP_Error) || $result->get_error_code() !== 'disconnected') { throw new \RuntimeException($method . ' did not reject the detached SKU'); }
    }
    echo "Detached SKU publish guards passed\n";
}
