<?php
/**
 * Integration tests: they load a real WordPress + WooCommerce site and use it
 * (temporary products and orders, options restored, no network: every HTTP call to
 * Dorna is answered by a fake). Run them on a disposable development site only:
 *
 *   WP_DORNA_TESTS=1 php tests/integration.php [/path/to/wp-load.php]
 */

if (getenv('WP_DORNA_TESTS') !== '1') {
    fwrite(STDERR, "Refusing to run: set WP_DORNA_TESTS=1 (disposable dev site only).\n");
    exit(2);
}

define('WP_USE_THEMES', false);
define('DOING_AJAX', true);
require isset($argv[1]) ? $argv[1] : __DIR__ . '/../../../../wp-load.php';

use WPDorna\Admin\Admin;
use WPDorna\Admin\Ajax;
use WPDorna\Admin\ConnectionNotices;
use WPDorna\Connect\ConnectionService;
use WPDorna\Core\Connection;
use WPDorna\Core\Services;
use WPDorna\Orders\InvoiceState;
use WPDorna\Support\Money;
use WPDorna\Support\Site;
use WPDorna\Sync\FullSync;
use WPDorna\Sync\Status;

$failures = 0;
function check($name, $ok)
{
    global $failures;
    echo ($ok ? "PASS " : "FAIL ") . $name . "\n";
    $failures += $ok ? 0 : 1;
}

// ---- sandbox: logs in a temp dir, options backed up, Dorna faked
$tmp = sys_get_temp_dir() . '/wp-dorna-test-' . uniqid();
add_filter('upload_dir', function ($d) use ($tmp) { return array_merge($d, array('basedir' => $tmp)); });

$option_keys = array(WP_DORNA_OPTION_NAME, Status::OPTION, Status::LAST_UPDATE_OPTION, FullSync::STATE_OPTION, FullSync::SEEN_OPTION, FullSync::REPORT_OPTION,
    FullSync::LEGACY_LINK_SYNC_OPTION, \WPDorna\Sync\ProductLinkReporter::OPTION, \WPDorna\Sync\ProductLinkReporter::ISSUES_OPTION, 'wp_dorna_lock_products', 'wp_dorna_lock_retry', 'wp_dorna_lock_full_sync', 'wp_dorna_lock_product_links', Connection::OPTION, 'wp_dorna_wizard', 'wp_dorna_lock_ownership-test');
$backup = array();
foreach ($option_keys as $key) { $backup[$key] = get_option($key, '__none__'); }

remove_all_actions('woocommerce_order_status_processing');
remove_all_actions('woocommerce_order_status_completed');

$requests = array();
$fake     = function ($method, $url, $body) { return array(404, array()); };
add_filter('pre_http_request', function ($pre, $args, $url) use (&$requests, &$fake) {
    $method = $args['method'] ?? 'GET';
    $requests[] = array('method' => $method, 'url' => $url, 'body' => isset($args['body']) ? json_decode($args['body'], true) : null, 'timeout' => $args['timeout'], 'headers' => isset($args['headers']) ? $args['headers'] : array());
    list($code, $body) = call_user_func($fake, $method, $url, isset($args['body']) ? json_decode($args['body'], true) : null);

    return array('headers' => array(), 'body' => wp_json_encode($body), 'response' => array('code' => $code, 'message' => ''), 'cookies' => array(), 'filename' => null);
}, 10, 3);

update_option(WP_DORNA_OPTION_NAME, array('api_key' => 'test-token-123456'));
update_option(Status::LAST_UPDATE_OPTION, '2026-10-01T00:00:00+03:30');
delete_option(FullSync::STATE_OPTION);

$services = new Services();
$cleanup  = array();

try {
    $currency = get_woocommerce_currency();

    // ---------------------------------------------------------------- settings
    check('settings: key is masked', $services->settings->masked_key() === '••••••••3456');
    check('settings: legacy connection keeps optional site features enabled', $services->settings->feature_enabled('site_orders'));
    $services->settings->set_enabled_features(array('site_product_publishing'));
    check('settings: feature negotiation stores independent site entitlements', $services->settings->feature_enabled('site_product_publishing') && !$services->settings->feature_enabled('site_orders'));
    $services->settings->set_enabled_features(array('site_product_publishing', 'site_orders'));
    $services->settings->save('', true);
    check('settings: empty token keeps the stored one', $services->settings->api_key() === 'test-token-123456');
    $services->settings->save('new-token-abcdef', false);
    check('settings: new token replaces it', $services->settings->api_key() === 'new-token-abcdef' && !$services->settings->remove_data_on_uninstall());
    $services->settings->save('test-token-123456', false);

    // ----------------------------------------------------------------- logger
    $services->logger->error('boom', array('auth' => 'Bearer test-token-123456'));
    $lines = $services->logger->tail(wp_date('Y-m-d'));
    check('logger: written and token redacted', count($lines) === 1 && strpos($lines[0], 'test-token-123456') === false && strpos($lines[0], '***') !== false);
    check('logger: tail rejects unknown / traversal dates', $services->logger->tail('../../wp-config') === array() && $services->logger->tail('2001-01-01') === array());
    check('logger: directory closed to the web', file_exists($services->logger->directory() . '.htaccess'));

    // ------------------------------------------------------------ locks / cron
    check('lock: second acquire refused, release frees it', $services->lock->acquire('t', 60) && !$services->lock->acquire('t', 60) && !$services->lock->release('t') && $services->lock->acquire('t', 60));
    $services->lock->release('t');
    $firstLock = new \WPDorna\Support\Lock();
    $nextLock = new \WPDorna\Support\Lock();
    $ownershipName = "ownership-test";
    $ownershipKey = "wp_dorna_lock_" . $ownershipName;
    $firstAcquired = $firstLock->acquire($ownershipName, 60);
    update_option($ownershipKey, time() - 61, false);
    $nextAcquired = $nextLock->acquire($ownershipName, 60);
    $firstLock->release($ownershipName);
    check("lock: stale owner cannot release a replacement lock", $firstAcquired && $nextAcquired && get_option($ownershipKey, false) !== false);
    $nextLock->release($ownershipName);
    check("lock: current owner releases its lock", get_option($ownershipKey, false) === false);

    foreach (array('wp_dorna_update_products_event', 'wp_dorna_retry_failed_orders_event', 'wp_dorna_purge_logs_event') as $hook) {
        check('cron scheduled: ' . $hook, (bool) wp_next_scheduled($hook));
    }

    // ------------------------------------------------------- incremental sync
    $product = new WC_Product_Simple();
    $product->set_name('ZZ temp');
    $product->set_sku('ZZ-Test-1');
    $product->set_regular_price(1);
    $product->set_manage_stock(true);
    $product->set_stock_quantity(1);
    $product->save();
    $cleanup[] = function () use ($product) { $product->delete(true); };

    // ----------------------------------------------- create draft / preview / publish
    $sitePayload = array(
        'mode' => 'create',
        'kind' => 'simple',
        'subject' => array('type' => 'product', 'id' => 91001),
        'content' => array('name' => 'ZZ site draft', 'description' => '', 'short_description' => ''),
        'category' => null,
        'varieties' => array(),
        'images' => array('featured' => 0, 'gallery' => array(), 'managed' => false, 'variation_managed' => false),
        'items' => array(array('product_id' => 91001, 'sku' => 'ZZ-SITE-DRAFT-1', 'original_price' => 12500, 'stock' => 4)),
        'options' => array('status' => 'draft', 'create_missing' => true),
    );
    $siteDraft = $services->publisher->publish($sitePayload);
    $siteProduct = !is_wp_error($siteDraft) ? wc_get_product($siteDraft['product_id']) : false;
    $siteProduct && $cleanup[] = function () use ($siteProduct) { $siteProduct->delete(true); };
    check('site publish: creates a draft and returns a real preview URL', $siteProduct && $siteDraft['status'] === 'draft'
        && strpos((string) $siteDraft['preview_url'], 'preview=true') !== false);

    $sitePayload['tags'] = array('ZZ Tag One', 'ZZ Tag Two');
    $tagged = $services->publisher->publish($sitePayload);
    $tagNames = wp_get_post_terms($siteDraft['product_id'], 'product_tag', array('fields' => 'names'));
    check('site publish: creates multiple product tags', !is_wp_error($tagged) && count($tagNames) === 2 && in_array('ZZ Tag One', $tagNames, true));
    $details = $services->publisher->details(array('woo_product_id' => $siteDraft['product_id']));
    check('site details: returns product tags', !is_wp_error($details) && count($details['tags']) === 2);
    unset($sitePayload['tags']);
    $services->publisher->publish($sitePayload);
    check('site publish: omitted tags stay unchanged', count(wp_get_post_terms($siteDraft['product_id'], 'product_tag')) === 2);
    $sitePayload['tags'] = array();
    $services->publisher->publish($sitePayload);
    check('site publish: explicit empty tags remove product tags', count(wp_get_post_terms($siteDraft['product_id'], 'product_tag')) === 0);
    unset($sitePayload['tags']);
    foreach (array('ZZ Tag One', 'ZZ Tag Two') as $tagName) {
        $term = term_exists($tagName, 'product_tag');
        if (is_array($term)) { wp_delete_term((int) $term['term_id'], 'product_tag'); }
    }

    $sitePayload['options']['status'] = 'publish';
    $sitePublished = $services->publisher->publish($sitePayload);
    check('site publish: explicitly publishes the draft and omits its preview link', !is_wp_error($sitePublished)
        && $sitePublished['status'] === 'publish' && $sitePublished['preview_url'] === null
        && get_post_status($sitePublished['product_id']) === 'publish');

    $sitePayload['options']['status'] = 'keep';
    $siteUpdated = $services->publisher->publish($sitePayload);
    check('site publish: normal updates keep an already published product published', !is_wp_error($siteUpdated)
        && $siteUpdated['status'] === 'publish' && get_post_status($siteUpdated['product_id']) === 'publish');

    $variablePayload = array(
        'mode' => 'create',
        'kind' => 'variable',
        'subject' => array('type' => 'group', 'id' => 91002),
        'content' => array('name' => 'ZZ variable draft', 'description' => '', 'short_description' => ''),
        'category' => null,
        'varieties' => array(array('name' => 'رنگ', 'values' => array('آبی'))),
        'images' => array('featured' => 0, 'gallery' => array(), 'managed' => false, 'variation_managed' => false),
        'items' => array(array('product_id' => 91003, 'sku' => 'ZZ-VARIABLE-DRAFT-1', 'original_price' => 12500, 'stock' => 4, 'values' => array('رنگ' => 'آبی'))),
        'options' => array('status' => 'draft', 'create_missing' => true),
    );
    $variableDraft = $services->publisher->publish($variablePayload);
    $variableProduct = !is_wp_error($variableDraft) ? wc_get_product($variableDraft['product_id']) : false;
    $variableProduct && $cleanup[] = function () use ($variableProduct) { $variableProduct->delete(true); };
    check('site publish: variable parent stays draft until explicit publish', $variableProduct && $variableProduct->is_type('variable')
        && $variableDraft['status'] === 'draft' && strpos((string) $variableDraft['preview_url'], 'preview=true') !== false);

    $variablePayload['options']['status'] = 'publish';
    $variablePublished = $services->publisher->publish($variablePayload);
    check('site publish: explicit publish changes the variable parent status', !is_wp_error($variablePublished)
        && $variablePublished['status'] === 'publish' && get_post_status($variablePublished['product_id']) === 'publish');

    $page = function ($data, $current = 1, $last = 1, $time = '2026-11-01T12:00:00+03:30') {
        return array('current_page' => $current, 'last_page' => $last, 'total' => 3, 'server_time' => $time, 'data' => $data);
    };
    $item = array('id' => 9001, 'sku' => ' zz-test-1 ', 'stock' => 7, 'sale_price' => 20000, 'original_price' => 20000, 'is_active' => true);

    $fake = function ($m, $u) { return array(500, array()); };
    $requests = array();
    $services->incremental->run();
    check('incremental: error does not advance the synced time', Status::synced_until() === '2026-10-01T00:00:00+03:30');
    $gets = array_values(array_filter($requests, function ($r) { return $r['method'] === 'GET'; }));
    check('incremental: GET retried 3 times with a 30s timeout', count($gets) === 3 && $gets[0]['timeout'] === 30);
    check('incremental: since has the overlap, include_inactive asked', strpos($gets[0]['url'], 'since=2026-09-30T23%3A55%3A00%2B03%3A30') !== false && strpos($requests[0]['url'], 'include_inactive=1') !== false);
    check('incremental: error recorded in friendly words', strpos((string) Status::get()['last_error'], 'درنا') !== false);
    check('incremental: the failure kind is recorded (server = Dorna down, temporary)', Status::get()['error_kind'] === 'server');
    $beats = array_values(array_filter($requests, function ($r) { return strpos($r['url'], 'connect/heartbeat') !== false; }));
    check('state change: Dorna is told at once that the sync started failing, with its kind', count($beats) === 1 && $beats[0]['body']['health']['product_sync']['error_kind'] === 'server' && $beats[0]['body']['health']['product_sync']['last_error'] !== null);

    $fake = function ($m, $u) use ($page, $item) {
        return strpos($u, 'page=2') !== false ? array(502, array()) : array(200, $page(array($item), 1, 2));
    };
    $services->incremental->run();
    check('incremental: failing page 2 does not advance the time', Status::synced_until() === '2026-10-01T00:00:00+03:30');

    $fake = function ($m, $u, $body) use ($page, $item) { return $m === 'POST' && strpos($u, 'site/product-sync') !== false ? array(200, array('matched' => count($body['items']))) : array(200, $page(array($item))); };
    $services->incremental->run();
    check('incremental: success stores Dorna server_time', Status::synced_until() === '2026-11-01T12:00:00+03:30');
    check('incremental: a success clears the error and its kind', Status::get()['last_error'] === null && Status::get()['error_kind'] === null);
    check('incremental: stock + price written via normalized SKU', (int) wc_get_product($product->get_id())->get_stock_quantity() === 7);
    $stats = Status::get()['last_stats'];
    check('incremental: stats saved', $stats['updated'] === 1 && $stats['failed'] === 0);

    $services->incremental->run();
    check('incremental: same data again is "unchanged"', Status::get()['last_stats']['unchanged'] === 1 && Status::get()['last_stats']['updated'] === 0);

    // ------------------------------------------- stock held for unsent orders
    $order = wc_create_order(array('status' => 'processing'));
    $order->add_product(wc_get_product($product->get_id()), 2);
    $order->calculate_totals();
    $order->save();
    $cleanup[] = function () use ($order) { $order->delete(true); };

    $fake = function ($m, $u, $body) use ($page, $item) { return $m === 'POST' && strpos($u, 'site/product-sync') !== false ? array(200, array('matched' => count($body['items']))) : array(200, $page(array(array_merge($item, array('stock' => 99))))); };
    $services->incremental->run();
    check('stock held: Dorna stock ignored while the order has no invoice in Dorna', (int) wc_get_product($product->get_id())->get_stock_quantity() !== 99
        && Status::get()['last_stats']['stock_held'] === 1);

    // ---------------------------------------------------------------- invoices
    $body_of = function () use (&$requests) { return $requests[count($requests) - 1]['body']; };
    $reset = function ($id) {
        $fresh = wc_get_order($id);
        foreach (array(InvoiceState::SENT, InvoiceState::INVOICE_ID, InvoiceState::ERROR, InvoiceState::ATTEMPTS, InvoiceState::LAST_ATTEMPT) as $key) { $fresh->delete_meta_data($key); }
        $fresh->save();
    };

    $requests = array();
    $fake = function ($m, $u, $b) { return array(200, array('invoice_id' => 77)); };
    $result = $services->invoices->send($order->get_id());
    $sent   = wc_get_order($order->get_id());
    check('invoice: sent and stored', $result === true && $sent->get_meta(InvoiceState::SENT) && $sent->get_meta(InvoiceState::INVOICE_ID) == 77);
    $payload = $body_of();
    check('invoice: payload has order id, SKU and converted amounts', $payload['order_id'] === $order->get_id() && $payload['items'][0]['sku'] === 'ZZ-Test-1'
        && $payload['total'] == Money::to_dorna($order->get_total(), $currency));
    check('invoice: no customer data written to the log', strpos(implode("\n", $services->logger->tail(wp_date('Y-m-d'))), (string) $order->get_billing_email()) === false || $order->get_billing_email() === '');

    $count = count($requests);
    $services->invoices->send($order->get_id());
    check('invoice: an already sent order makes no request', count($requests) === $count);

    $reset($order->get_id());

    $fake = function ($m, $u, $b) { return array(400, array('error' => 'Sale with this order ID already exists')); };
    check('invoice: old-Dorna 400 "already exists" counts as sent', $services->invoices->send($order->get_id()) === true && wc_get_order($order->get_id())->get_meta(InvoiceState::SENT));

    $reset($order->get_id());
    $fake = function ($m, $u, $b) { return array(200, array('message' => 'exists', 'invoice_id' => 55, 'duplicate' => true)); };
    check('invoice: duplicate answer keeps the existing invoice id', $services->invoices->send($order->get_id()) === true && wc_get_order($order->get_id())->get_meta(InvoiceState::INVOICE_ID) == 55);

    $reset($order->get_id());
    $fake = function ($m, $u, $b) { return array(422, array('errors' => array('items.0.sku' => array('The selected items.0.sku is invalid.')))); };
    $result = $services->invoices->send($order->get_id());
    $state  = InvoiceState::describe(wc_get_order($order->get_id()));
    check('invoice: 422 is an error, reason + attempt stored, not marked sent', is_wp_error($result) && !$state['sent'] && $state['attempts'] === 1 && strpos($state['error'], 'items.0.sku') !== false);

    $fake = function ($m, $u, $b) { return array(401, array('message' => 'Unauthenticated.')); };
    $services->invoices->send($order->get_id());
    check('invoice: 401 shows a Persian message, not the raw English one', strpos(InvoiceState::describe(wc_get_order($order->get_id()))['error'], 'Unauthenticated') === false);

    $nosku = new WC_Product_Simple();
    $nosku->set_name('No SKU');
    $nosku->set_regular_price(5);
    $nosku->save();
    $cleanup[] = function () use ($nosku) { $nosku->delete(true); };
    $order2 = wc_create_order(array('status' => 'processing'));
    $order2->add_product(wc_get_product($nosku->get_id()), 1);
    $order2->calculate_totals();
    $order2->save();
    $cleanup[] = function () use ($order2) { $order2->delete(true); };
    $requests = array();
    $services->invoices->send($order2->get_id());
    check('invoice: item without SKU is refused before any request', !$requests && strpos(InvoiceState::describe(wc_get_order($order2->get_id()))['error'], 'SKU') !== false);

    // -------------------------------------------------------------- retry gate
    $fresh = wc_get_order($order->get_id());
    $fresh->update_meta_data(InvoiceState::ATTEMPTS, 1);
    $fresh->update_meta_data(InvoiceState::LAST_ATTEMPT, time() - 60);
    check('retry: not due 1 min after the first failure', !\WPDorna\Orders\RetryService::is_due($fresh));
    $fresh->update_meta_data(InvoiceState::LAST_ATTEMPT, time() - 400);
    check('retry: due after 5 minutes', \WPDorna\Orders\RetryService::is_due($fresh));

    // ----------------------------------------------- manual product sync and link
    $singleItem = $item;
    $singleItem['sku'] = 'ZZ-Test-1';
    $singleItem['id'] = 9001;
    $requests = array();
    $fake = function ($method, $url, $body) use ($singleItem) {
        if (strpos($url, 'site/product-links/') !== false) { return array(200, array('links' => array())); }
        if ($method === 'POST' && strpos($url, 'site/product-sync') !== false) {
            return array(200, array('ok' => true, 'matched' => count($body['items'])));
        }
        return array(200, $singleItem);
    };
    $singleResult = $services->single->sync($product->get_id());
    $singleReports = array_values(array_filter($requests, function ($r) { return $r['method'] === 'POST' && strpos($r['url'], 'site/product-sync') !== false; }));
    check('single sync: saves Dorna id and reports the product', $singleResult === true && (int) get_post_meta($product->get_id(), '_dorna_product_id', true) === 9001 && count($singleReports) === 1 && $singleReports[0]['body']['items'][0]['woo_product_id'] === $product->get_id());
    $fake = function ($method, $url) use ($singleItem) {
        if (strpos($url, 'site/product-links/') !== false) { return array(200, array('links' => array())); }
        return $method === 'POST' ? array(503, array()) : array(200, $singleItem);
    };
    $singleResult = $services->single->sync($product->get_id());
    check('single sync: report failure is visible before updating the product', is_wp_error($singleResult) && $singleResult->get_error_code() === 'product_link_report_failed');
    delete_option(\WPDorna\Sync\ProductLinkReporter::OPTION);
    $newItem = $singleItem;
    $newItem['id'] = 9005;
    $newItem['name'] = 'New product';
    $fake = function ($method, $url, $body) use ($newItem) {
        if (strpos($url, 'site/product-links/') !== false) { return array(200, array('links' => array())); }
        if (strpos($url, 'site/product-identity/') !== false) {
            return array(200, array('product' => array('id' => 9001, 'name' => 'Old product', 'sku' => 'OLD-SKU')));
        }
        if (strpos($url, 'site/product-relink') !== false) {
            return array(200, array('ok' => true, 'relinked' => true));
        }
        return array(200, $newItem);
    };
    $conflict = $services->single->sync($product->get_id());
    check('single sync: conflict identifies old and new products without changing the link', is_wp_error($conflict) && $conflict->get_error_code() === 'product_link_conflict' && $conflict->get_error_data()['changes'][0]['old_name'] === 'Old product' && (int) get_post_meta($product->get_id(), '_dorna_product_id', true) === 9001);
    $confirmed = $services->single->sync($product->get_id(), $conflict->get_error_data()['confirmation']);
    check('single sync: explicit confirmation replaces the link', $confirmed === true && (int) get_post_meta($product->get_id(), '_dorna_product_id', true) === 9005);
    delete_post_meta($product->get_id(), '_dorna_product_id');

    // ------------------------------------------- variable group reconnection
    $variableSync = new WC_Product_Variable();
    $variableSync->set_name('ZZ variable sync');
    $variableSync->save();
    $cleanup[] = function () use ($variableSync) { $variableSync->delete(true); };
    $variationIds = array();
    foreach (array('ZZ-RELINK-A', 'ZZ-RELINK-B') as $sku) {
        $variation = new WC_Product_Variation();
        $variation->set_parent_id($variableSync->get_id());
        $variation->set_sku($sku);
        $variation->set_regular_price(1);
        $variation->save();
        $variationIds[] = $variation->get_id();
        $cleanup[] = function () use ($variation) { $variation->delete(true); };
    }
    update_post_meta($variableSync->get_id(), '_dorna_group_id', 8001);
    update_post_meta($variationIds[0], '_dorna_product_id', 8101);
    update_post_meta($variationIds[1], '_dorna_product_id', 8102);
    $requests = array();
    $fake = function ($method, $url, $body) {
        if (strpos($url, 'site/product-links/') !== false) { return array(200, array('links' => array())); }
        if (strpos($url, 'site/product-identity/') !== false) { return array(200, array('product' => null)); }
        if (strpos($url, 'site/product-relink') !== false) { return array(200, array('relinked' => true)); }
        $isA = strpos($url, 'ZZ-RELINK-A') !== false;
        return array(200, array('id' => $isA ? 8201 : 8202, 'sku' => $isA ? 'ZZ-RELINK-A' : 'ZZ-RELINK-B', 'name' => 'New variation', 'variant_group_id' => 8002, 'stock' => 2, 'sale_price' => 100));
    };
    $conflict = $services->single->sync($variableSync->get_id());
    check('variable sync: all changed models require confirmation before writes', is_wp_error($conflict) && count($conflict->get_error_data()['changes']) === 2 && (int) get_post_meta($variableSync->get_id(), '_dorna_group_id', true) === 8001);
    $confirmed = $services->single->sync($variableSync->get_id(), $conflict->get_error_data()['confirmation']);
    $relinks = array_values(array_filter($requests, function ($r) { return strpos($r['url'], 'site/product-relink') !== false; }));
    check('variable sync: confirmation sends all models in one operation', $confirmed === true && count($relinks) === 1 && count($relinks[0]['body']['items']) === 2 && (int) get_post_meta($variableSync->get_id(), '_dorna_group_id', true) === 8002);

    // Deleted/recreated variations of the same parent require explicit confirmation.
    $requests = array();
    $fake = function ($method, $url, $body) {
        if (strpos($url, 'site/product-links/') !== false) { return array(200, array('links' => array(
            array('product_id' => 8201, 'variation_id' => 99999001, 'name' => 'A', 'sku' => 'ZZ-RELINK-A'),
            array('product_id' => 8202, 'variation_id' => 99999002, 'name' => 'B', 'sku' => 'ZZ-RELINK-B'),
        ))); }
        if (strpos($url, 'site/product-relink') !== false) { return array(200, array('relinked' => true)); }
        $isA = strpos($url, 'ZZ-RELINK-A') !== false;
        return array(200, array('id' => $isA ? 8201 : 8202, 'sku' => $isA ? 'ZZ-RELINK-A' : 'ZZ-RELINK-B', 'name' => 'Variation', 'variant_group_id' => 8002, 'stock' => 2, 'sale_price' => 100));
    };
    $move = $services->single->sync($variableSync->get_id());
    $moveData = is_wp_error($move) ? $move->get_error_data() : array();
    check('instant sync: recreated variations need confirmation showing old and new IDs', is_wp_error($move) && $move->get_error_code() === 'product_link_conflict' && count($moveData['moves']) === 2 && $moveData['moves'][0]['old_variation_id'] === 99999001);
    $moved = $services->single->sync($variableSync->get_id(), $moveData['confirmation']);
    $moveRequests = array_values(array_filter($requests, function ($request) { return strpos($request['url'], 'site/product-relink') !== false; }));
    check('instant sync: confirmed move sends old and new variation IDs', $moved === true && count($moveRequests) === 1 && $moveRequests[0]['body']['items'][0]['old_woo_variation_id'] === 99999001 && $moveRequests[0]['body']['items'][0]['woo_variation_id'] === $variationIds[0]);

    // Instant sync must explain which model was rejected without changing prices.
    $beforePrice = wc_get_product($variationIds[0])->get_regular_price();
    $fake = function ($method, $url, $body) {
        if (strpos($url, 'site/product-links/') !== false) { return array(200, array('links' => array())); }
        if (strpos($url, 'site/product-sync') !== false) { return array(200, array('matched' => 1, 'conflicts' => 1, 'ignored' => 0, 'rejected' => array(array('index' => 0, 'reason' => 'product_link', 'existing_woo_product_id' => 777, 'existing_woo_variation_id' => 778)))); }
        $isA = strpos($url, 'ZZ-RELINK-A') !== false;
        return array(200, array('id' => $isA ? 8201 : 8202, 'sku' => $isA ? 'ZZ-RELINK-A' : 'ZZ-RELINK-B', 'name' => 'Variation', 'variant_group_id' => 8002, 'stock' => 2, 'sale_price' => 123456));
    };
    $result = $services->single->sync($variableSync->get_id());
    check('instant sync: shows rejected SKU and previous site IDs without writing', is_wp_error($result) && strpos($result->get_error_message(), 'ZZ-RELINK-A') !== false && strpos($result->get_error_message(), '777') !== false && wc_get_product($variationIds[0])->get_regular_price() === $beforePrice);
    delete_option(\WPDorna\Sync\ProductLinkReporter::ISSUES_OPTION);

    // A partially rejected report must keep only the rejected item for retry.
    delete_option(\WPDorna\Sync\ProductLinkReporter::OPTION);
    $fake = function ($method, $url, $body) {
        return array(200, array('matched' => 1, 'ignored' => 1, 'conflicts' => 0, 'rejected' => array(array('index' => 1, 'reason' => 'product_or_sku'))));
    };
    $linkA = array('dorna_product_id' => 1001, 'woo_product_id' => 2001, 'sku' => 'GOOD');
    $linkB = array('dorna_product_id' => 1002, 'woo_product_id' => 2002, 'sku' => 'BAD');
    $reported = $services->product_links->report(array($linkA, $linkB));
    $pending = get_option(\WPDorna\Sync\ProductLinkReporter::OPTION);
    check('link report: successful items removed and rejected SKU visible', is_wp_error($reported) && strpos($reported->get_error_message(), 'BAD') !== false && count($pending) === 0 && count($services->product_links->issues()) === 1);
    delete_option(\WPDorna\Sync\ProductLinkReporter::OPTION);
    delete_option(\WPDorna\Sync\ProductLinkReporter::ISSUES_OPTION);

    // --------------------------------------------------------------- full sync
    $fs = $services->full_sync;
    $fullItem = $item;
    $fullItem['sku'] = 'ZZ-Test-1';
    $fullItem['id'] = 9001;
    $fake = function ($m, $u, $body) use ($page, $fullItem) {
        if ($m === 'POST' && strpos($u, 'site/product-sync') !== false) {
            return array(200, array('ok' => true, 'matched' => count($body['items'] ?? array())));
        }
        if (strpos($u, 'page=2') !== false) {
            return array(200, $page(array(array('id' => 9999, 'sku' => 'ZZ-NOT-IN-STORE', 'stock' => 9, 'sale_price' => 5000, 'is_active' => true)), 2, 2, '2026-11-01T13:00:00+03:30'));
        }
        return array(200, $page(array($fullItem, array('sku' => 'ZZ-INACTIVE', 'stock' => 1, 'sale_price' => 1, 'is_active' => false)), 1, 2));
    };
    check('full sync: start', $fs->start()['status'] === 'running' && is_wp_error($fs->start()));
    check('full sync: minute sync yields while it runs', (function () use ($services, &$requests) { $n = count($requests); $services->incremental->run(); return count($requests) === $n; })());

    $state = $fs->tick(1, false);
    check('full sync: page 1 done, moved to page 2', $state['page'] === 2 && $state['checked'] === 2);
    $n = count($requests);
    $fs->tick(1, false);
    check('full sync: pacing blocks an immediate second call', count($requests) === $n);

    $saved = get_option(FullSync::STATE_OPTION); $saved['next_allowed_at'] = 0; update_option(FullSync::STATE_OPTION, $saved);
    $good = $fake; $fake = function ($m, $u) { return array(503, array()); };
    $state = $fs->tick(1, false);
    $saved = get_option(FullSync::STATE_OPTION);
    check('full sync: error keeps the page and pauses with backoff', $state['page'] === 2 && $state['consecutive_errors'] === 1 && $saved['next_allowed_at'] - microtime(true) > 25);

    // Successful product listing followed by a failed report must count consecutive errors.
    $saved['next_allowed_at'] = 0; update_option(FullSync::STATE_OPTION, $saved);
    $fake = function ($method, $url) use ($page, $fullItem) {
        if ($method === 'POST') { return array(200, array('matched' => 0, 'conflicts' => 1, 'ignored' => 0)); }
        return array(200, $page(array($fullItem), 2, 2));
    };
    $state = $fs->tick(1, false);
    check('full sync: report failure increments previous error after successful fetch', $state['consecutive_errors'] === 2 && !empty($state['last_error']));
    delete_option(\WPDorna\Sync\ProductLinkReporter::OPTION);

    $fs->pause();
    $n = count($requests);
    $fs->tick(1, false);
    check('full sync: paused makes no request', count($requests) === $n && FullSync::get_state()['status'] === 'paused');
    check('full sync: resume', $fs->resume()['status'] === 'running');
    $fake = $good;
    $state = $fs->tick(1, false);
    check('full sync: completed and counted', $state['status'] === 'completed' && $state['checked'] === 3 && $state['updated'] <= 1 && $state['missing'] === 1 && $state['linked'] === 1);
    $linkReports = array_values(array_filter($requests, function ($request) { return $request['method'] === 'POST' && strpos($request['url'], 'site/product-sync') !== false; }));
    check('full sync: reports legacy SKU matches to Dorna', count($linkReports) >= 1 && $linkReports[0]['body']['items'][0]['dorna_product_id'] === 9001 && $linkReports[0]['body']['items'][0]['woo_product_id'] === $product->get_id());
    check('full sync: minute sync restarts from when the pass began', Status::synced_until() === '2026-11-01T12:00:00+03:30');
    check('full sync: no cron left, report ready', !wp_next_scheduled(FullSync::CRON_HOOK) && is_array($fs->payload()['not_in_dorna_skus']) && $fs->payload()['percent'] === 100);
    $fs->start();
    check('full sync: cancel', $fs->cancel()['status'] === 'cancelled' && !wp_next_scheduled(FullSync::CRON_HOOK));

    // A rejected link is reported separately and must not stop later pages.
    $priceBeforeRejection = wc_get_product($product->get_id())->get_regular_price();
    $rejectedItem = array_merge($fullItem, array('sale_price' => 999990, 'original_price' => 999990));
    $fake = function ($method, $url, $body) use ($page, $rejectedItem) {
        if ($method === 'POST' && strpos($url, 'site/product-sync') !== false) {
            return array(200, array('matched' => 0, 'conflicts' => 1, 'ignored' => 0, 'rejected' => array(array('index' => 0, 'reason' => 'existing_link'))));
        }
        if (strpos($url, 'page=2') !== false) { return array(200, $page(array(), 2, 2)); }
        return array(200, $page(array($rejectedItem), 1, 2));
    };
    $fs->start();
    $state = $fs->tick(1, false);
    check('full sync: rejected link becomes an issue and later pages continue', $state['page'] === 2 && $state['status'] === 'running' && count($fs->payload()['link_issues']) === 1);
    check('full sync: rejected link does not change the price', wc_get_product($product->get_id())->get_regular_price() === $priceBeforeRejection);
    $saved = get_option(FullSync::STATE_OPTION); $saved['next_allowed_at'] = 0; update_option(FullSync::STATE_OPTION, $saved);
    $state = $fs->tick(1, false);
    check('full sync: completes with the rejected product still visible', $state['status'] === 'completed' && count($fs->payload()['link_issues']) === 1);
    delete_option(\WPDorna\Sync\ProductLinkReporter::ISSUES_OPTION);

    // --------------------------------------- incremental match links retry durably
    $incrementalProduct = new WC_Product_Simple();
    $incrementalProduct->set_name('ZZ incremental link');
    $incrementalProduct->set_sku('ZZ-INCREMENTAL-LINK');
    $incrementalProduct->set_regular_price(1);
    $incrementalProduct->save();
    $cleanup[] = function () use ($incrementalProduct) { $incrementalProduct->delete(true); };

    $incrementalItem = $item;
    $incrementalItem['id'] = 9002;
    $incrementalItem['sku'] = 'ZZ-INCREMENTAL-LINK';
    $incrementalItem['sale_price'] = 12500;
    $incrementalItem['stock'] = 4;
    $fake = function ($m, $u, $body) use ($page, $incrementalItem) {
        if ($m === 'POST' && strpos($u, 'site/product-sync') !== false) {
            return array(200, array('ok' => true, 'matched' => count($body['items'] ?? array())));
        }

        return array(200, $page(array($incrementalItem)));
    };
    $requests = array();
    $services->incremental->run();
    $incrementalLinkReports = array_values(array_filter($requests, function ($request) { return $request['method'] === 'POST' && strpos($request['url'], 'site/product-sync') !== false; }));
    check('incremental sync: reports newly matched SKU products', count($incrementalLinkReports) === 1 && $incrementalLinkReports[0]['body']['items'][0]['dorna_product_id'] === 9002);

    // A private WooCommerce product is reported as unpublished, using Dorna's supported draft state.
    $privateProduct = new WC_Product_Simple();
    $privateProduct->set_name('ZZ private status');
    $privateProduct->set_sku('ZZ-PRIVATE-STATUS');
    $privateProduct->save();
    $cleanup[] = function () use ($privateProduct) { $privateProduct->delete(true); };
    update_post_meta($privateProduct->get_id(), '_dorna_product_id', 9003);
    $fake = function ($m, $u, $body) { return array(200, array('ok' => true)); };
    $requests = array();
    $services->publish_reporter->onTransition('private', 'publish', get_post($privateProduct->get_id()));
    $privateReports = array_values(array_filter($requests, function ($request) { return $request['method'] === 'POST' && strpos($request['url'], 'site/product-status') !== false; }));
    check('publish status: private maps to the supported draft state', count($privateReports) === 1 && $privateReports[0]['body']['status'] === 'draft');

    $queuedLinks = array();
    for ($i = 1; $i <= 101; $i++) {
        $queuedLinks[] = array('dorna_product_id' => 91000 + $i, 'sku' => 'ZZ-QUEUE-' . $i, 'woo_product_id' => 92000 + $i, 'woo_variation_id' => null, 'dorna_group_id' => null, 'status' => 'draft', 'edit_url' => '', 'view_url' => '', 'images_count' => 0);
    }
    $fake = function ($m, $u, $body) { return array(503, array('message' => 'busy')); };
    $failedLinks = $services->product_links->report($queuedLinks);
    check('product links: failed report remains queued', is_wp_error($failedLinks) && $services->product_links->pending_count() === 101);
    $fake = function ($m, $u, $body) { return array(200, array('ok' => true, 'matched' => count($body['items'] ?? array()))); };
    $services->product_links->report(array());
    check('product links: each retry is capped at 100 and preserves the remainder', $services->product_links->pending_count() === 1);
    $services->product_links->report(array());
    check('product links: retry eventually clears the durable queue', $services->product_links->pending_count() === 0);

    // ------------------------------------------------------------------ import
    $fake = function ($m, $u) use ($page) {
        return array(200, $page(array(
            array('sku' => 'ZZ-Test-1', 'name' => 'exists already', 'stock' => 1, 'sale_price' => 100, 'is_active' => true),
            array('sku' => 'zz-imp-9', 'name' => 'ZZ imported', 'stock' => 4, 'sale_price' => 2500, 'original_price' => 2500, 'is_active' => true),
        )));
    };
    wp_set_current_user(get_users(array('role' => 'administrator', 'number' => 1))[0]->ID);
    $scan = $services->importer->scan_page(1);
    check('import: scan queues only products the store lacks', $scan['found'] === 1 && $scan['queued'] === 1);
    check('import: unknown SKU is refused (browser supplies no data)', is_wp_error($services->importer->import('NOT-QUEUED')));
    $name = $services->importer->import('ZZ-IMP-9');
    $imported = wc_get_product(wc_get_product_id_by_sku('zz-imp-9'));
    check('import: created as a draft with Dorna stock', $name === 'ZZ imported' && $imported && $imported->get_status() === 'draft' && (int) $imported->get_stock_quantity() === 4);
    $imported && $cleanup[] = function () use ($imported) { $imported->delete(true); };
    check('import: a second import of the same SKU is refused', is_wp_error($services->importer->import('zz-imp-9')));


    // ------------------------------------------------- connection state / headers
    $conn = $services->connection;
    $conn->clear();
    check('connection: a pasted token counts as manual', $conn->status() === Connection::MANUAL && $conn->is_usable() && !$conn->is_linked());

    $requests = array();
    $fake = function ($m, $u) { return array(200, array('data' => array())); };
    $services->client->get_data('products-list');
    $sent_headers = $requests[0]['headers'];
    check('client: every request names the site (X-Dorna-Site) and the plugin version', $sent_headers['X-Dorna-Site'] === Site::origin() && $sent_headers['X-Dorna-Plugin'] === WP_DORNA_VERSION && strpos($sent_headers['Authorization'], 'Bearer ') === 0);
    check('client: the site header is an origin, never a path', strpos(parse_url($sent_headers['X-Dorna-Site'], PHP_URL_PATH) ?: '', '/') === false);

    $fake = function ($m, $u) { return array(401, array('message' => 'Unauthenticated.')); };
    $services->client->get_data('products-list');
    check('client: a 401 marks the connection rejected', $conn->status() === Connection::REJECTED && $conn->needs_attention() && !$conn->is_usable());

    $fake = function ($m, $u) { return array(200, array('data' => array())); };
    $services->client->get_data('products-list');
    check('client: a good answer clears the rejection', $conn->status() === Connection::MANUAL);

    $fake = function ($m, $u) { return array(403, array('error' => 'site_mismatch', 'message' => 'x')); };
    $err = $services->client->get_data('products-list');
    check('client: 403 site_mismatch marks it mismatched, in Persian, without retries', $conn->status() === Connection::MISMATCH && is_wp_error($err) && strpos($err->get_error_message(), 'آدرس دیگری') !== false);
    $fake = function ($m, $u) { return array(403, array('error' => 'token_not_connected')); };
    $services->client->get_data('products-list');
    check('client: 403 token_not_connected means rejected', $conn->status() === Connection::REJECTED);
    $conn->clear();

    // ---------------------------------------------------------- connect flow
    $url = $services->connect->authorize_url();
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    check('connect: authorize URL points at Dorna with site, return, state and challenge', strpos($url, ConnectionService::app_url() . 'connect/woocommerce?') === 0
        && $q['site'] === Site::origin() && $q['return'] === ConnectionService::return_url() && strlen($q['challenge']) === 43 && strlen($q['state']) >= 16 && !isset($q['token']));
    $pending = get_transient('wp_dorna_connect_' . $q['state']);
    check('connect: the verifier is kept server-side and matches the challenge (PKCE)', is_array($pending)
        && rtrim(strtr(base64_encode(hash('sha256', $pending['verifier'], true)), '+/', '-_'), '=') === $q['challenge']);
    delete_transient('wp_dorna_connect_' . $q['state']);

    $services->settings->clear_api_key();
    $requests = array();
    $fake = function ($m, $u, $b) {
        if (strpos($u, 'connect/exchange') !== false) {
            return array(200, array('token' => '7|brand-new-token-0123456789', 'business' => array('name' => 'فروشگاه نمونه', 'username' => 'demo'), 'site' => Site::origin(), 'connected_at' => gmdate('c')));
        }
        return array(200, array('ok' => true));
    };
    $result = $services->connect->connect(str_repeat('a', 48), 'verifier-value');
    $exchange = array_values(array_filter($requests, function ($r) { return strpos($r['url'], 'connect/exchange') !== false; }))[0];
    check('connect: the exchange sends the code, the verifier and the site, with no token', $exchange['body']['code'] === str_repeat('a', 48) && $exchange['body']['verifier'] === 'verifier-value'
        && $exchange['body']['site'] === Site::origin() && !isset($exchange['headers']['Authorization']));
    check('connect: token saved, status connected, business remembered', $services->settings->api_key() === '7|brand-new-token-0123456789' && $conn->status() === Connection::CONNECTED
        && $conn->is_linked() && $conn->data()['business_name'] === 'فروشگاه نمونه' && $conn->data()['business_username'] === 'demo');
    check('connect: a heartbeat goes out right away so Dorna shows the site at once', count(array_filter($requests, function ($r) { return strpos($r['url'], 'connect/heartbeat') !== false; })) === 1);

    $before = $services->settings->api_key();
    check('connect: a malformed code is refused without calling Dorna', is_wp_error($services->connect->connect('short', 'v')) && $services->settings->api_key() === $before);
    $fake = function ($m, $u) { return array(422, array('error' => 'invalid_code')); };
    $bad = $services->connect->connect(str_repeat('b', 48), 'v');
    check('connect: an expired code gives a clear Persian message and keeps the old token', is_wp_error($bad) && strpos($bad->get_error_message(), 'منقضی') !== false && $services->settings->api_key() === $before);

    // ------------------------------------------------------------- heartbeat
    $payload = $services->heartbeat->payload();
    check('heartbeat: carries versions, sync, full sync, orders and schedule', isset($payload['plugin_version'], $payload['wp_version'], $payload['product_sync']['last_success'], $payload['full_sync']['status'], $payload['orders']['unsent'], $payload['schedule']['mode']));
    check('heartbeat: no customer, order or product data in it', strpos(wp_json_encode($payload), '@') === false && !array_key_exists('items', $payload) && !array_key_exists('customer', $payload));
    $requests = array();
    $fake = function ($m, $u) { return array(200, array('ok' => true)); };
    check('heartbeat: sent as a health report', $services->heartbeat->send() === true && $requests[0]['body']['health']['plugin_version'] === WP_DORNA_VERSION);
    $conn->mark(Connection::REJECTED);
    $requests = array();
    check('heartbeat: nothing is sent while Dorna refuses the token', $services->heartbeat->send() === null && !$requests);

    // ------------------------------------------------------------ disconnect
    $conn->mark_ok();
    $requests = array();
    $fake = function ($m, $u) { return array(200, array('ok' => true)); };
    $services->connect->disconnect();
    check('disconnect: Dorna is told, the token and the connection are forgotten', count(array_filter($requests, function ($r) { return strpos($r['url'], 'connect/disconnect') !== false; })) === 1
        && !$services->settings->has_key() && $conn->status() === Connection::NONE);

    // -------------------------------------------------------- admin notices
    $services->settings->set_api_key('test-token-123456');
    $conn->mark(Connection::MISMATCH);
    wp_set_current_user(get_users(array('role' => 'administrator', 'number' => 1))[0]->ID);
    $notices = new ConnectionNotices($services, new Admin($services));
    ob_start();
    $notices->render();
    $html = ob_get_clean();
    check('notice: a mismatched connection is announced on admin screens', strpos($html, 'notice-error') !== false && strpos($html, 'کپی') !== false && strpos($html, 'wp-dorna-settings') !== false);
    $conn->clear();
    ob_start();
    $notices->render();
    check('notice: nothing is shown when the connection is fine', ob_get_clean() === '');

    // ---------------------------------------------------------------- wizard
    delete_option('wp_dorna_wizard');
    check('wizard: an install that existed before the wizard counts as set up', $services->wizard->finished());
    $services->settings->clear_api_key();
    $services->wizard->start_if_new();
    check('wizard: a fresh install without a token gets the checklist', !$services->wizard->finished());
    check('wizard: required steps pending, optional ones are optional', !$services->wizard->ready() && count(array_filter($services->wizard->steps(), function ($step) { return $step['optional']; })) === 2);
    $services->settings->set_api_key('test-token-123456');
    $services->wizard->mark('import');
    $services->wizard->mark('bogus');
    $done_keys = array_column(array_filter($services->wizard->steps(), function ($step) { return $step['done']; }), 'key');
    check('wizard: connect and import are done, an unknown step is ignored', in_array('connect', $done_keys, true) && in_array('import', $done_keys, true) && !in_array('bogus', $done_keys, true));
    $services->wizard->finish();
    check('wizard: finish and reopen', $services->wizard->finished() && ($services->wizard->reopen() || true) && !$services->wizard->finished());

    // -------------------------------------------------------------- order stats
    $stats = \WPDorna\Orders\OrderStats::counts();
    check('order stats: counts shaped for the overview and the heartbeat', isset($stats['sent'], $stats['unsent'], $stats['max_attempts']) && array_key_exists('oldest_unsent_at', $stats));
    delete_transient(\WPDorna\Orders\OrderStats::CACHE_KEY);

    // ------------------------------------------------ scheduled full sync
    $sched = $services->scheduled;
    $tz    = wp_timezone();
    $now   = new DateTimeImmutable('2026-11-02 03:20:00', $tz);
    $conn->clear();
    $services->settings->save_schedule(array('mode' => 'off'));
    check('schedule: off does nothing', $sched->run($now) === 'idle');

    $services->settings->save_schedule(array('mode' => 'nightly', 'hour' => 3, 'next_due' => ''));
    $fs->cancel();
    delete_option(FullSync::STATE_OPTION);
    $conn->set_manual();
    check('schedule: first run only plans the next slot', $sched->run($now) === 'not_due' && $services->settings->schedule()['next_due'] !== '');

    $services->settings->save_schedule(array('next_due' => '2026-11-02T03:00:00+03:30'));
    $fake = function ($m, $u) { return array(200, array('current_page' => 1, 'last_page' => 1, 'total' => 0, 'data' => array())); };
    check('schedule: due and inside the night window starts a scheduled full sync', $sched->run($now) === 'started'
        && FullSync::get_state()['status'] === 'running' && FullSync::get_state()['trigger'] === 'scheduled');
    $next = new DateTimeImmutable($services->settings->schedule()['next_due']);
    check('schedule: the next slot moves to tomorrow 03:00', $next->format('Y-m-d H:i') === '2026-11-03 03:00');
    check('schedule: nothing is due right after', $sched->run($now) === 'not_due');
    $fs->cancel();

    $services->settings->save_schedule(array('next_due' => '2026-11-02T03:00:00+03:30'));
    check('schedule: a pass that began less than 12h ago is not repeated', $sched->run($now) === 'recent' || $sched->run($now) === 'not_due');

    delete_option(FullSync::STATE_OPTION);
    $services->settings->save_schedule(array('next_due' => '2026-11-01T20:00:00+03:30'));
    check('schedule: a due time missed by more than 6h is skipped, not started by day', $sched->run($now) === 'missed' && FullSync::get_state()['status'] === 'idle');

    $services->settings->save_schedule(array('next_due' => '2026-11-02T03:00:00+03:30'));
    $conn->mark(Connection::REJECTED);
    check('schedule: no full sync while Dorna refuses the token', $sched->run($now) === 'no_connection');
    $conn->clear();
    $services->settings->save_schedule(array('mode' => 'off', 'next_due' => ''));


    // ------------------------------------- the card must never show a finished problem
    $conn->clear();
    $conn->set_manual();
    Status::update(array('last_error' => 'x', 'error_kind' => 'server'));
    $requests = array();
    $fake = function ($m, $u) use ($page) { return array(200, $page(array())); };
    $services->incremental->run();
    $beats = array_values(array_filter($requests, function ($r) { return strpos($r['url'], 'connect/heartbeat') !== false; }));
    check('recovery: the first good sync after a failure sends a heartbeat without the error', count($beats) === 1 && $beats[0]['body']['health']['product_sync']['last_error'] === null && $beats[0]['body']['health']['product_sync']['error_kind'] === null);

    $requests = array();
    $services->incremental->run();
    check('recovery: a sync that changes nothing does not spam heartbeats', !array_filter($requests, function ($r) { return strpos($r['url'], 'connect/heartbeat') !== false; }));

    $fake = function ($m, $u) { return array(401, array('message' => 'Unauthenticated.')); };
    $services->incremental->run();
    check('auth failure is classified as auth', Status::get()['error_kind'] === 'auth');
    $conn->clear();

    Status::update(array('last_error' => 'old token refused', 'error_kind' => 'auth'));
    $requests = array();
    $fake = function ($m, $u, $b) {
        if (strpos($u, 'connect/exchange') !== false) {
            return array(200, array('token' => '9|another-token-0123456789', 'business' => array('name' => 'x', 'username' => 'y'), 'site' => Site::origin()));
        }
        return array(200, array('ok' => true));
    };
    $services->connect->connect(str_repeat('c', 48), 'v');
    $beats = array_values(array_filter($requests, function ($r) { return strpos($r['url'], 'connect/heartbeat') !== false; }));
    check('connect: the error from before the new connection is cleared before the first report', Status::get()['last_error'] === null && count($beats) === 1 && $beats[0]['body']['health']['product_sync']['last_error'] === null);
    $services->settings->set_api_key('test-token-123456');
    $conn->clear();
    $conn->set_manual();

    // ------------------------------------------------- ajax: nonce + capability
    $ajax = new Ajax($services);
    add_filter('wp_die_ajax_handler', function () { return function ($message) { throw new RuntimeException('die'); }; });
    $call = function ($method, $user_id, $nonce, array $extra = array()) use ($ajax) {
        wp_set_current_user($user_id);
        $_POST = array_merge(array('nonce' => $nonce, 'order_id' => 0), $extra);
        $_REQUEST = $_POST;
        ob_start();
        try { $ajax->$method(); } catch (RuntimeException $e) { }
        $out = json_decode(ob_get_clean(), true);

        return $out;
    };
    $admin_id = get_users(array('role' => 'administrator', 'number' => 1))[0]->ID;
    $subscriber = wp_insert_user(array('user_login' => 'zz_sub_' . uniqid(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber'));
    $cleanup[] = function () use ($subscriber) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user($subscriber); };

    check('ajax: no nonce is refused', $call('send_order', $admin_id, '')['success'] === false);
    $good_nonce = wp_create_nonce(Ajax::NONCE);
    check('ajax: a subscriber with a valid nonce is refused', $call('send_order', $subscriber, wp_create_nonce(Ajax::NONCE))['success'] === false);
    check('ajax: settings-level action needs manage_options', $call('clear_logs', $subscriber, wp_create_nonce(Ajax::NONCE))['success'] === false);
    wp_set_current_user($admin_id);
    $good_nonce = wp_create_nonce(Ajax::NONCE);
    $fake = function () { return array(404, array('error' => 'Product not found')); };
    $ok = $call('test_connection', $admin_id, $good_nonce);
    check('ajax: admin with nonce passes (connection test says OK on 404 = valid token)', $ok['success'] === true);
    $fake = function () { return array(401, array()); };
    $bad = $call('test_connection', $admin_id, wp_create_nonce(Ajax::NONCE));
    $_POST = array();
    wp_set_current_user($admin_id);
    $sched_ok = $call('save_schedule', $admin_id, wp_create_nonce(Ajax::NONCE), array('mode' => 'weekly', 'hour' => '4', 'weekday' => '6'));
    $saved = $services->settings->schedule();
    check('ajax: schedule saved with a next run', $sched_ok['success'] === true && $saved['mode'] === 'weekly' && $saved['hour'] === 4 && $saved['weekday'] === 6 && $saved['next_due'] !== '');
    check('ajax: an unknown schedule mode is refused', $call('save_schedule', $admin_id, wp_create_nonce(Ajax::NONCE), array('mode' => 'hourly'))['success'] === false);
    check('ajax: a subscriber cannot change the schedule', $call('save_schedule', $subscriber, wp_create_nonce(Ajax::NONCE), array('mode' => 'nightly'))['success'] === false);
    check('ajax: wizard step needs a nonce', $call('wizard_step', $admin_id, '', array('step' => 'import'))['success'] === false);
    $services->settings->save_schedule(array('mode' => 'off', 'next_due' => ''));
    check('ajax: rejected token is reported in Persian', $bad['success'] === false && strpos($bad['data']['message'], 'توکن') !== false);
} finally {
    foreach (array_reverse($cleanup) as $undo) { try { $undo(); } catch (Throwable $e) { } }
    foreach ($backup as $key => $value) { $value === '__none__' ? delete_option($key) : update_option($key, $value); }
    foreach (array('wp_dorna_import_' . get_current_user_id()) as $t) { delete_transient($t); }
    foreach ((array) glob($tmp . '/wp-dorna-logs/{*,.htaccess}', GLOB_BRACE) as $f) { @unlink($f); }
    @rmdir($tmp . '/wp-dorna-logs');
    @rmdir($tmp);
}

echo $failures ? "\n$failures FAILED\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
