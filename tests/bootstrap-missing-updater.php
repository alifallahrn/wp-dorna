<?php
/** A missing optional updater must not disable the core plugin. */
define('WPINC', 'wp-includes');
$hooks = array();
function plugin_dir_path($file) { return dirname($file) . '/'; }
function plugin_dir_url($file) { return 'https://shop.example/plugins/wp-dorna/'; }
function register_activation_hook($file, $callback) {}
function register_deactivation_hook($file, $callback) {}
function add_action($hook, $callback) { global $hooks; $hooks[$hook] = $callback; }
function current_user_can($capability) { return $capability === 'update_plugins'; }
function esc_html__($text, $domain = '') { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
$dir = sys_get_temp_dir() . '/wp-dorna-updater-test-' . bin2hex(random_bytes(8));
$root = getenv('WP_DORNA_TEST_ROOT') ?: dirname(__DIR__);
if (!mkdir($dir) || !copy($root . '/wp-dorna.php', $dir . '/wp-dorna.php')) { throw new RuntimeException('Could not create updater fixture'); }
try {
    require $dir . '/wp-dorna.php';
    if (!isset($hooks['plugins_loaded'], $hooks['admin_notices'])) { throw new RuntimeException('Missing updater did not preserve core and register a notice'); }
    ob_start(); $hooks['admin_notices'](); $notice = ob_get_clean();
    if (strpos($notice, 'notice-warning') === false || strpos($notice, 'افزونه') === false) { throw new RuntimeException('Updater recovery notice was not shown'); }
    echo "Missing updater leaves core active and shows recovery notice\n";
} finally {
    unlink($dir . '/wp-dorna.php');
    rmdir($dir);
}
