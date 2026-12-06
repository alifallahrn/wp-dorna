<?php
namespace WPDorna\Api { class Client { const PRODUCT_BY_SKU_ENDPOINT = 'product-by-sku'; public $response; public $calls = 0; public function get_data($endpoint) { $this->calls++; return $this->response; } } }
namespace WPDorna\Sync { class ProductWriter { const META_DISCONNECTED = '_dorna_sync_disconnected'; const META_EXCLUDED_PRODUCTS = '_dorna_excluded_product_ids'; } }
namespace {
    class WP_Error {}
    class FakeProduct { public function get_id() { return 296; } public function get_sku() { return '1015'; } }
    function get_post_meta($id, $key, $single) { global $meta; return $meta[$key] ?? ''; }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    require __DIR__ . '/../src/Orders/InvoiceService.php';
    $class = new \ReflectionClass(\WPDorna\Orders\InvoiceService::class);
    $service = $class->newInstanceWithoutConstructor(); $client = new \WPDorna\Api\Client();
    $property = $class->getProperty('client'); $property->setAccessible(true); $property->setValue($service, $client);
    $method = $class->getMethod('disconnectedForInvoice'); $method->setAccessible(true); $product = new FakeProduct();
    $meta = array('_dorna_excluded_product_ids' => array(11007));
    $client->response = array('id' => 11007);
    if ($method->invoke($service, $product) !== true) throw new \RuntimeException('Excluded product order was accepted');
    $client->response = array('id' => 28482);
    if ($method->invoke($service, $product) !== false) throw new \RuntimeException('Unrelated product order was rejected');
    $client->response = new WP_Error();
    if (!($method->invoke($service, $product) instanceof WP_Error)) throw new \RuntimeException('Unknown product identity was accepted');
    $meta = array(); $calls = $client->calls;
    if ($method->invoke($service, $product) !== false || $client->calls !== $calls) throw new \RuntimeException('Ordinary products required an extra request');
    echo "Excluded product order tests passed\n";
}
