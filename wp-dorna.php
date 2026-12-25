<?php
/**
 * Plugin Name: WP Dorna
 * Plugin URI: https://github.com/alifallahrn/wp-dorna
 * Description: A WooCommerce integration plugin for the Dorna platform. It keeps product prices and stock in sync and sends orders to Dorna as invoices.
 * Version: 1.10.3
 * Author: Ali Fallah
 * Author URI: https://dornaapp.ir
 * License: GPL2
 * Text Domain: wp-dorna
 * Domain Path: /languages
 * Requires at least: 5.3
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 */

use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

// If this file is called directly, abort.
if (! defined('WPINC')) {
    die;
}

// WordPress can load another copy while an update is being installed.
if (defined('WP_DORNA_FILE')) {
    return;
}

// This is the only bundled dependency. Its own loader supports multiple copies,
// whereas Composer's generated global initializer can collide during upgrades.
$wpDornaUpdateLibrary = __DIR__ . '/vendor/yahnis-elsts/plugin-update-checker/plugin-update-checker.php';
if (is_readable($wpDornaUpdateLibrary) && !class_exists('YahnisElsts\\PluginUpdateChecker\\v5p6\\PucFactory', false)) {
    try {
        require_once $wpDornaUpdateLibrary;
    } catch (\Throwable $e) {
        // The plugin can still run; an administrator is notified below.
    }
}

define('WP_DORNA_VERSION', '1.10.3');
define('WP_DORNA_FILE', __FILE__);
define('WP_DORNA_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WP_DORNA_PLUGIN_URL', plugin_dir_url(__FILE__));
define('WP_DORNA_API_URL', 'https://my.dornaapp.ir/api/v1/');
define('WP_DORNA_OPTION_NAME', 'wp_dorna_settings');

spl_autoload_register(function ($class) {
    $prefix = 'WPDorna\\';

    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $file = WP_DORNA_PLUGIN_DIR . 'src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

    if (is_readable($file)) {
        require $file;
    }
});

register_activation_hook(__FILE__, array('WPDorna\Core\Lifecycle', 'activate'));
register_deactivation_hook(__FILE__, array('WPDorna\Core\Lifecycle', 'deactivate'));

add_action('init', function () {
    load_plugin_textdomain('wp-dorna', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

add_action('plugins_loaded', array('WPDorna\Core\Plugin', 'boot'));

add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

$wpDornaUpdaterAvailable = false;
if (class_exists(PucFactory::class)) {
    try {
        $wpDornaUpdateChecker = PucFactory::buildUpdateChecker('https://github.com/alifallahrn/wp-dorna', __FILE__, 'wp-dorna');
        $wpDornaUpdateChecker->getVcsApi()->enableReleaseAssets();
        $wpDornaUpdaterAvailable = true;
    } catch (\Throwable $e) {
        $wpDornaUpdaterAvailable = false;
    }
}

if (!$wpDornaUpdaterAvailable) {
    add_action('admin_notices', function () {
        if (!current_user_can('update_plugins')) {
            return;
        }
        echo '<div class="notice notice-warning"><p>' . esc_html__('بررسی خودکار بروزرسانی افزونه درنا در دسترس نیست. نسخه کامل افزونه را دوباره نصب کنید.', 'wp-dorna') . '</p></div>';
    });
}
