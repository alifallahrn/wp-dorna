<?php
namespace YahnisElsts\PluginUpdateChecker\v5 {
    class PucFactory {
        public static function addVersion($general, $class, $version) {}
        public static function buildUpdateChecker($url, $file, $slug) { return new \FakeUpdateChecker(); }
    }
}
namespace {
    class ComposerAutoloaderInit498cd9734dd600df8e6d83e79142eacb {}
    class FakeUpdateChecker { public function getVcsApi() { return $this; } public function enableReleaseAssets() {} }
    define('WPINC', 'wp-includes');
    $hooks = array();
    function plugin_dir_path($file) { return dirname($file) . '/'; }
    function plugin_dir_url($file) { return 'https://shop.example/plugins/wp-dorna/'; }
    function register_activation_hook($file, $callback) {}
    function register_deactivation_hook($file, $callback) {}
    function add_action($hook, $callback) { global $hooks; $hooks[] = $hook; }
    $root = getenv('WP_DORNA_TEST_ROOT') ?: dirname(__DIR__);
    chdir($root);
    require $root . '/wp-dorna.php';
    if (!in_array('plugins_loaded', $hooks, true)) { throw new \RuntimeException('Core plugin hooks were not registered'); }
    $before = count($hooks);
    $copy = tempnam(sys_get_temp_dir(), 'wp-dorna-boot-');
    if (!$copy || !copy($root . '/wp-dorna.php', $copy)) { throw new \RuntimeException('Could not create the update fixture'); }
    try {
        set_error_handler(function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
        require $copy;
        restore_error_handler();
        if (count($hooks) !== $before) { throw new \RuntimeException('A second plugin copy registered duplicate hooks'); }
    } finally {
        unlink($copy);
    }
    echo "Bootstrap survives a duplicate Composer loader\n";
}
