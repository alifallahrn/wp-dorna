<?php
namespace WPDorna\Core { class Services {} }
namespace WPDorna\Admin { class View { public static $data; public static function render($view, $data) { self::$data = $data; } } }
namespace {
    define('DAY_IN_SECONDS', 86400);
    class WC_Order {
        public function get_id() { return 42; }
        public function get_edit_order_url() { return '/order/42'; }
        public function get_date_created() { return null; }
        public function get_total() { return 100; }
        public function get_currency() { return 'IRT'; }
        public function get_meta($key) { return ''; }
    }
    class WC_Order_Refund {}
    function wc_get_orders($args) { $GLOBALS['query'] = $args; return (object) array('orders' => array(new WC_Order_Refund(), new WC_Order()), 'total' => 1, 'max_num_pages' => 1); }
    function wc_price($amount, $args) { return (string) $amount; }
    function wp_strip_all_tags($value) { return strip_tags($value); }
    require __DIR__ . '/../src/Admin/Pages/Page.php';
    require __DIR__ . '/../src/Admin/Pages/OrdersPage.php';
    require __DIR__ . '/../src/Orders/InvoiceState.php';
    $page = new \WPDorna\Admin\Pages\OrdersPage(new \WPDorna\Core\Services());
    $page->render();
    $rows = \WPDorna\Admin\View::$data['rows'];
    if ($GLOBALS['query']['type'] !== 'shop_order' || count($rows) !== 1 || $rows[0]['id'] !== 42 || $rows[0]['edit_url'] !== '/order/42') {
        fwrite(STDERR, "FAIL order query and refund handling\n");
        exit(1);
    }
    echo "PASS order query and refund handling\n";
}
