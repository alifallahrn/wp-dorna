<?php
namespace WPDorna\Support { class Site { public static function origin() { return 'https://shop.example'; } } }
namespace {
    define('WP_DORNA_VERSION', '1.9.5');
    function wp_json_encode($value) { return json_encode($value); }
    class FakeSettings { public function capabilities() { return array('ping', 'product.lifecycle'); } }
    require __DIR__ . '/../src/Rest/CommandController.php';
    $class = new \ReflectionClass(\WPDorna\Rest\CommandController::class);
    $controller = $class->newInstanceWithoutConstructor();
    $settings = $class->getProperty('settings'); $settings->setAccessible(true); $settings->setValue($controller, new FakeSettings());
    $method = $class->getMethod('dispatch'); $method->setAccessible(true);
    $result = $method->invoke($controller, 'ping', array(), 'id', 'secret');
    if (($result['version'] ?? '') !== '1.9.5' || !in_array('product.lifecycle', $result['capabilities'] ?? array(), true)) { throw new \RuntimeException('Ping does not announce capabilities'); }
    $key = $class->getMethod('cacheKey'); $key->setAccessible(true);
    $ping = $key->invoke($controller, '7', 'ping', 'secret', array('nonce' => 'a'));
    if ($ping === 'wp_dorna_cmd_' . md5('7') || $ping === $key->invoke($controller, '7', 'product.lifecycle', 'secret', array('nonce' => 'a')) || $ping === $key->invoke($controller, '7', 'ping', 'other-secret', array('nonce' => 'a')) || $ping === $key->invoke($controller, '7', 'ping', 'secret', array('nonce' => 'b')) || $ping !== $key->invoke($controller, '7', 'ping', 'secret', array('nonce' => 'a'))) { throw new \RuntimeException('Command cache keys are not scoped correctly'); }
    echo "Ping capability test passed\n";
}
