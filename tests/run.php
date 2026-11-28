<?php
/**
 * Unit tests for the pure helpers. No WordPress needed:
 *
 *   php tests/run.php
 */

define('DAY_IN_SECONDS', 86400);
define('WP_DORNA_OPTION_NAME', 'wp_dorna_test_options');

$test_options = array();
function get_option($key, $default = array())
{
    global $test_options;
    return array_key_exists($key, $test_options) ? $test_options[$key] : $default;
}
function update_option($key, $value, $autoload = null)
{
    global $test_options;
    $test_options[$key] = $value;
    return true;
}

require __DIR__ . '/../src/Support/Sku.php';
require __DIR__ . '/../src/Support/Money.php';
require __DIR__ . '/../src/Support/Backoff.php';
require __DIR__ . '/../src/Support/SchedulePlan.php';
require __DIR__ . '/../src/Support/Site.php';
require __DIR__ . '/../src/Support/Signature.php';
require __DIR__ . '/../src/Publish/AttributeSlug.php';
require __DIR__ . '/../src/Core/Settings.php';
require __DIR__ . '/../src/Storefront/OrderStatus.php';
require __DIR__ . '/../src/Storefront/Tracking.php';

use WPDorna\Publish\AttributeSlug;
use WPDorna\Support\Backoff;
use WPDorna\Support\Money;
use WPDorna\Support\SchedulePlan;
use WPDorna\Support\Signature;
use WPDorna\Support\Site;
use WPDorna\Support\Sku;
use WPDorna\Core\Settings;
use WPDorna\Storefront\OrderStatus;
use WPDorna\Storefront\Tracking;

$failures = 0;

function check($name, $ok)
{
    global $failures;
    echo ($ok ? "PASS " : "FAIL ") . $name . "\n";
    $failures += $ok ? 0 : 1;
}

// SKU normalization
check('sku: trims and lowercases', Sku::normalize('  AB-12 ') === 'ab-12');
check('sku: persian digits', Sku::normalize('ک۱۲۳') === 'ک123');
check('sku: arabic digits', Sku::normalize('A٤٥٦') === 'a456');
check('sku: empty stays empty', Sku::normalize('   ') === '');
check('sku: null is safe', Sku::normalize(null) === '');

// Money: Toman <-> Dorna
check('money: IRT to dorna x10', Money::to_dorna(1000, 'IRT') === 10000);
check('money: other currency untouched', Money::to_dorna(1000, 'IRR') === 1000);
check('money: from dorna /10', Money::from_dorna(10000, 'IRT') === 1000);
check('money: from dorna keeps null', Money::from_dorna(null, 'IRT') === null);
check('money: from dorna other currency untouched', Money::from_dorna(500, 'USD') === 500);

// Invoice retry backoff: 5 min, doubling, capped at 6 hours
check('backoff: no attempts -> no wait', Backoff::invoice_delay(0) === 0);
check('backoff: 1st failure 5 min', Backoff::invoice_delay(1) === 300);
check('backoff: 3rd failure 20 min', Backoff::invoice_delay(3) === 1200);
check('backoff: capped at 6h', Backoff::invoice_delay(30) === 21600);

// Full sync error pause: 30s, 60s ... 5 min
check('error delay: 1st 30s', Backoff::error_delay(1) === 30);
check('error delay: 3rd 120s', Backoff::error_delay(3) === 120);
check('error delay: capped at 300s', Backoff::error_delay(10) === 300);
check('error delay: 0 treated as first', Backoff::error_delay(0) === 30);

// Site origin: scheme + host (+ non-default port), never a path
check('site: strips path and query', Site::origin_of('https://Shop.Example.ir/blog/wp-admin?x=1') === 'https://shop.example.ir');
check('site: keeps a port', Site::origin_of('http://127.0.0.1:8083/wp') === 'http://127.0.0.1:8083');
check('site: refuses non http(s)', Site::origin_of('ftp://example.ir') === '' && Site::origin_of('javascript:alert(1)') === '' && Site::origin_of('') === '');

// Scheduled full sync: next due time
$tz  = new DateTimeZone('Asia/Tehran');
$at  = function ($text) use ($tz) { return new DateTimeImmutable($text, $tz); };
check('schedule: nightly before the hour is today', SchedulePlan::next_due($at('2026-11-02 01:00'), 'nightly', 3)->format('Y-m-d H:i') === '2026-11-02 03:00');
check('schedule: nightly after the hour is tomorrow', SchedulePlan::next_due($at('2026-11-02 03:00'), 'nightly', 3)->format('Y-m-d H:i') === '2026-11-03 03:00');
check('schedule: nightly crosses the month end', SchedulePlan::next_due($at('2026-11-30 22:00'), 'nightly', 3)->format('Y-m-d H:i') === '2026-12-01 03:00');
// 2026-11-02 is a Monday (w=1); Saturday = 6
check('schedule: weekly picks the coming weekday', SchedulePlan::next_due($at('2026-11-02 10:00'), 'weekly', 4, 6)->format('Y-m-d H:i') === '2026-11-07 04:00');
check('schedule: weekly on the same weekday after the hour waits a week', SchedulePlan::next_due($at('2026-11-07 05:00'), 'weekly', 4, 6)->format('Y-m-d H:i') === '2026-11-14 04:00');
check('schedule: weekly on the same weekday before the hour is today', SchedulePlan::next_due($at('2026-11-07 01:00'), 'weekly', 4, 6)->format('Y-m-d H:i') === '2026-11-07 04:00');
check('schedule: hour is clamped', SchedulePlan::next_due($at('2026-11-02 00:00'), 'nightly', 99)->format('H') === '23');
check('schedule: window accepts a late start', SchedulePlan::in_window($at('2026-11-02 05:00'), $at('2026-11-02 03:00')));
check('schedule: window refuses a start more than 6h late', !SchedulePlan::in_window($at('2026-11-02 10:00'), $at('2026-11-02 03:00')));
check('schedule: window refuses an early start', !SchedulePlan::in_window($at('2026-11-02 02:59'), $at('2026-11-02 03:00')));

// Command channel signature (HMAC over timestamp + raw body)
$secret = 'site-secret';
$body   = '{"id":"7","type":"ping","payload":{}}';
$now    = time();
$sig    = Signature::make($now, $body, $secret);
check('signature: a fresh correctly signed body passes', Signature::check($now, $body, $secret, $sig));
check('signature: a tampered body is refused', !Signature::check($now, $body . ' ', $secret, $sig));
check('signature: another key is refused', !Signature::check($now, $body, 'other', $sig));
check('signature: an old timestamp is refused', !Signature::check($now - 400, $body, $secret, $sig));
check('signature: a future timestamp within skew passes', Signature::check($future = $now + 60, $body, $secret, Signature::make($future, $body, $secret)));
check('signature: nonsense is refused', !Signature::check('x', $body, $secret, $sig));
check('signature: same origin ignores www', Signature::sameSite('https://shop.example.ir', 'https://www.shop.example.ir'));
check('signature: another host is refused', !Signature::sameSite('https://shop.example.ir', 'https://evil.example.ir'));
check('signature: a different scheme is refused', !Signature::sameSite('https://shop.example.ir', 'http://shop.example.ir'));

// Variety name -> stable ASCII attribute slug, label stays Persian
check('slug: colour', AttributeSlug::forName('رنگ') === 'color');
check('slug: size', AttributeSlug::forName(' سایز ') === 'size');
check('slug: unknown is deterministic', AttributeSlug::forName('طعم') === AttributeSlug::forName('طعم'));
check('slug: unknown is ascii', preg_match('/^[a-z0-9-]+$/', AttributeSlug::forName('حالت')) === 1);
check('slug: zwnj is ignored', AttributeSlug::normalize('رنگ‌ها') === AttributeSlug::normalize('رنگ ها'));
check('slug: empty has a fallback', AttributeSlug::forName('   ') === 'dorna-variety');

// Per-business feature entitlements received from Dorna.
$settings = new Settings();
check('features: old server keeps optional site workflows available', $settings->feature_enabled('site_orders') && $settings->feature_enabled('site_product_publishing'));
$settings->set_enabled_features(array('site_product_publishing'));
check('features: product publishing can be enabled without site orders', $settings->feature_enabled('site_product_publishing') && !$settings->feature_enabled('site_orders'));
$settings->set_enabled_features(array());
check('features: empty entitlement list disables both optional workflows', !$settings->feature_enabled('site_orders') && !$settings->feature_enabled('site_product_publishing'));
check('features: ready-to-ship WooCommerce status is disabled with site orders', !OrderStatus::isEnabled());
$tracking = new Tracking($settings);
ob_start();
$tracking->renderAccount(null);
$tracking->renderEmail(null);
$trackingOutput = ob_get_clean();
check('features: storefront tracking safely renders nothing with site orders off', $trackingOutput === '');

echo $failures ? "\n$failures FAILED\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
