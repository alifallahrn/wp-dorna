<?php

namespace WPDorna\Admin;

use WPDorna\Core\Services;
use WPDorna\Orders\InvoiceState;

/**
 * Every request: nonce, capability, then a thin call into a service.
 */
class Ajax
{
    const NONCE = 'wp_dorna_admin';

    private $services;

    public function __construct(Services $services)
    {
        $this->services = $services;
    }

    public function register()
    {
        foreach (array('test_connection', 'full_sync', 'import_scan', 'import_list', 'import_product', 'sync_product', 'disconnect_variation', 'search_variation_products', 'connect_variation', 'send_order', 'unsent_orders', 'clear_logs', 'save_schedule', 'wizard_step', 'wizard_finish') as $action) {
            add_action('wp_ajax_wp_dorna_' . $action, array($this, $action));
        }
    }

    private function guard($capability = 'manage_woocommerce')
    {
        if (!check_ajax_referer(self::NONCE, 'nonce', false)) {
            wp_send_json_error(array('message' => __('نشست شما منقضی شده است؛ صفحه را دوباره باز کنید.', 'wp-dorna')), 403);
        }

        if (!current_user_can($capability)) {
            wp_send_json_error(array('message' => __('اجازه‌ی انجام این کار را ندارید.', 'wp-dorna')), 403);
        }
    }

    private function input($key)
    {
        return isset($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- guard() runs first
    }

    private function respond($result, array $success = array())
    {
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success($success);
    }

    public function test_connection()
    {
        $this->guard('manage_options');

        $result = $this->services->client->ping();

        $result['ok'] ? wp_send_json_success($result) : wp_send_json_error($result);
    }

    public function full_sync()
    {
        $this->guard();

        $sync = $this->services->full_sync;

        switch ($this->input('command')) {
            case 'start':
                $result = $sync->start();
                if (is_wp_error($result)) {
                    wp_send_json_error(array('message' => $result->get_error_message()));
                }
                break;
            case 'pause':
                $sync->pause();
                break;
            case 'resume':
                $sync->resume();
                break;
            case 'cancel':
                $sync->cancel();
                break;
            case 'tick':
                $sync->tick(1, false);
                break;
        }

        wp_send_json_success($sync->payload());
    }

    public function import_scan()
    {
        $this->guard();

        $result = $this->services->importer->scan_page((int) $this->input('page'));

        $this->respond($result, is_wp_error($result) ? array() : $result);
    }

    public function import_list()
    {
        $this->guard();

        wp_send_json_success(array('products' => $this->services->importer->queued()));
    }

    public function import_product()
    {
        $this->guard();

        $result = $this->services->importer->import($this->input('sku'));

        $this->respond($result, array('name' => is_wp_error($result) ? '' : $result));
    }

    public function sync_product()
    {
        $this->guard();

        $productId = (int) $this->input('product_id');
        if (!current_user_can('edit_post', $productId)) {
            wp_send_json_error(array('message' => __('اجازه ویرایش این محصول را ندارید.', 'wp-dorna')), 403);
        }
        $confirmed = $this->input('confirmation');
        $result = $this->services->single->sync($productId, $confirmed);
        $summary = $this->services->single->last_summary();
        if (is_wp_error($result)) {
            $error = array('message' => $result->get_error_message(), 'summary' => $summary);
            if ($result->get_error_code() === 'product_link_conflict') {
                $error['conflict'] = $result->get_error_data();
            }
            wp_send_json_error($error);
        }
        wp_send_json_success(array('message' => __('بروزرسانی انجام شد.', 'wp-dorna'), 'summary' => $summary));
    }

    public function search_variation_products()
    {
        $this->guard();
        $parentId = (int) $this->input('product_id');
        $variationId = (int) $this->input('variation_id');
        $targetId = $variationId > 0 ? $variationId : $parentId;
        $variation = wc_get_product($targetId);
        if (!current_user_can('edit_post', $parentId) || !current_user_can('edit_post', $targetId)
            || !$variation || ($variationId > 0 && (!$variation->is_type('variation') || (int) $variation->get_parent_id() !== $parentId))
            || ($variationId === 0 && !$variation->is_type('simple'))) {
            wp_send_json_error(array('message' => __('اجازه ویرایش این مدل را ندارید.', 'wp-dorna')), 403);
        }
        $result = $this->services->variation_connect->search($this->input('query'));
        $this->respond($result, is_wp_error($result) ? array() : $result);
    }

    public function connect_variation()
    {
        $this->guard();
        $parentId = (int) $this->input('product_id');
        $variationId = (int) $this->input('variation_id');
        if (!current_user_can('edit_post', $parentId) || !current_user_can('edit_post', $variationId > 0 ? $variationId : $parentId)) {
            wp_send_json_error(array('message' => __('اجازه ویرایش این مدل را ندارید.', 'wp-dorna')), 403);
        }
        $result = $this->services->variation_connect->connect($parentId, $variationId, (int) $this->input('dorna_id'), $this->input('sku'));
        if (is_wp_error($result)) {
            $this->respond($result);
        }
        if (!empty($result['stock_held'])) {
            $result['message'] = __('اتصال و قیمت ثبت شد؛ موجودی به‌دلیل سفارش ارسال‌نشده به درنا تغییر نکرد.', 'wp-dorna');
        } elseif (empty($result['stock_available'])) {
            $result['message'] = __('اتصال و قیمت ثبت شد؛ موجودی از درنا دریافت نشد و تغییر نکرد.', 'wp-dorna');
        } else {
            $result['message'] = __('اتصال ثبت و قیمت و موجودی از درنا بروزرسانی شد.', 'wp-dorna');
        }
        wp_send_json_success($result);
    }

    public function disconnect_variation()
    {
        $this->guard();
        $parentId = (int) $this->input('product_id');
        $variationId = (int) $this->input('variation_id');
        if (!current_user_can('edit_post', $parentId) || !current_user_can('edit_post', $variationId > 0 ? $variationId : $parentId)) {
            wp_send_json_error(array('message' => __('اجازه ویرایش این مدل را ندارید.', 'wp-dorna')), 403);
        }
        $result = $this->services->variation_disconnect->disconnect($parentId, $variationId, (int) $this->input('dorna_id'));
        $this->respond($result, array('message' => __('اتصال قطع و کد کالا پاک شد.', 'wp-dorna')));
    }

    public function send_order()
    {
        $this->guard();

        $result = $this->services->invoices->send((int) $this->input('order_id'));

        $this->respond($result, array('message' => __('فاکتور سفارش در درنا ثبت شد.', 'wp-dorna')));
    }

    /**
     * Orders of the last 30 days without an invoice in Dorna, for "send all again".
     */
    public function unsent_orders()
    {
        $this->guard();

        $ids = wc_get_orders(array(
            'type'         => 'shop_order',
            'status'       => array('processing', 'completed'),
            'limit'        => 100,
            'return'       => 'ids',
            'orderby'      => 'date',
            'order'        => 'ASC',
            'date_created' => '>' . (time() - 30 * DAY_IN_SECONDS),
            'meta_key'     => InvoiceState::SENT,
            'meta_compare' => 'NOT EXISTS',
        ));

        wp_send_json_success(array('ids' => array_map('intval', $ids)));
    }

    /**
     * Nightly / weekly full sync: mode, hour, weekday. Saved as the plan for the next run.
     */
    public function save_schedule()
    {
        $this->guard();

        $mode = $this->input('mode');

        if (!in_array($mode, \WPDorna\Support\SchedulePlan::MODES, true)) {
            wp_send_json_error(array('message' => __('نوع زمان‌بندی معتبر نیست.', 'wp-dorna')));
        }

        $this->services->scheduled->save(array(
            'mode'    => $mode,
            'hour'    => max(0, min(23, (int) $this->input('hour'))),
            'weekday' => max(0, min(6, (int) $this->input('weekday'))),
        ));
        $this->services->wizard->mark('schedule');

        $schedule = $this->services->settings->schedule();

        wp_send_json_success(array(
            'mode'     => $schedule['mode'],
            'next_due' => $schedule['next_due'] ? Format::datetime($schedule['next_due']) : '',
            'message'  => $mode === 'off'
                ? __('سینک زمان‌بندی‌شده خاموش شد.', 'wp-dorna')
                : __('ذخیره شد.', 'wp-dorna'),
        ));
    }

    /** "Later" on an optional first-run step. */
    public function wizard_step()
    {
        $this->guard();

        $this->services->wizard->mark($this->input('step'));

        wp_send_json_success();
    }

    public function wizard_finish()
    {
        $this->guard();

        $this->services->wizard->finish();

        wp_send_json_success(array('url' => admin_url('admin.php?page=wp-dorna')));
    }

    public function clear_logs()
    {
        $this->guard('manage_options');

        $this->services->logger->clear();

        wp_send_json_success();
    }
}
