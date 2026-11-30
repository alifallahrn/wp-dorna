<?php

namespace WPDorna\Sync;

use WC_Product;
use WP_Error;
use WPDorna\Api\Client;

/**
 * "Update from Dorna" for one product (and its variations).
 */
class SingleSync
{
    private $client;
    private $writer;
    private $product_links;

    public function __construct(Client $client, ProductWriter $writer, ProductLinkReporter $product_links)
    {
        $this->client = $client;
        $this->writer = $writer;
        $this->product_links = $product_links;
    }

    /**
     * @return true|WP_Error
     */
    public function sync($product_id)
    {
        $product = wc_get_product($product_id);
        if (!$product) {
            return new WP_Error('not_found', __('محصول پیدا نشد.', 'wp-dorna'));
        }

        $targets = $product->is_type('variable')
            ? array_filter(array_map('wc_get_product', $product->get_children()))
            : array($product);

        if (!$targets) {
            return new WP_Error('no_sku', __('این محصول متغیری، زیرمجموعه ندارد.', 'wp-dorna'));
        }

        foreach ($targets as $target) {
            if (trim((string) $target->get_sku()) === '') {
                return new WP_Error('no_sku', __('کالا باید کد کالا (SKU) داشته باشد؛ در متغیرها، همه‌ی متغیرها.', 'wp-dorna'));
            }
        }

        $currency = get_woocommerce_currency();
        $pending = $this->writer->pending_invoice_product_ids();

        foreach ($targets as $target) {
            $data = $this->client->get_data(Client::PRODUCT_BY_SKU_ENDPOINT . '/' . rawurlencode($target->get_sku()));

            if (is_wp_error($data)) {
                $status = $data->get_error_data();
                if (is_array($status) && isset($status['status']) && $status['status'] === 404) {
                    return new WP_Error('not_in_dorna', sprintf(
                        /* translators: %s: product SKU */
                        __('کالایی با کد %s در درنا پیدا نشد.', 'wp-dorna'),
                        $target->get_sku()
                    ));
                }

                return $data;
            }

            if (empty($data['sku'])) {
                return new WP_Error('not_in_dorna', __('کالا در درنا پیدا نشد.', 'wp-dorna'));
            }

            $dornaId = (int) ($data['id'] ?? 0);
            if ($dornaId <= 0) {
                return new WP_Error('missing_product_id', __('شناسه کالا از درنا دریافت نشد؛ دوباره تلاش کنید.', 'wp-dorna'));
            }

            $knownId = (int) get_post_meta($target->get_id(), ProductWriter::META_PRODUCT, true);
            if ($knownId > 0 && $knownId !== $dornaId) {
                return new WP_Error('product_link_conflict', __('این کالا قبلاً به کالای دیگری در درنا متصل شده است. کد کالا را بررسی کنید.', 'wp-dorna'));
            }
            $groupId = (int) ($data['variant_group_id'] ?? 0);
            $parentId = $target->is_type('variation') ? (int) $target->get_parent_id() : 0;
            $knownGroup = $parentId ? (int) get_post_meta($parentId, '_dorna_group_id', true) : 0;
            if ($groupId > 0 && $knownGroup > 0 && $groupId !== $knownGroup) {
                return new WP_Error('product_group_conflict', __('این مدل به گروه دیگری در درنا متصل است. کد کالا را بررسی کنید.', 'wp-dorna'));
            }

            $this->writer->fill($target, $data, $currency, !isset($pending[$target->get_id()]));
            $target->save();
            if (!$knownId) {
                update_post_meta($target->get_id(), ProductWriter::META_PRODUCT, $dornaId);
            }
            if ($groupId > 0 && $parentId && !$knownGroup) {
                update_post_meta($parentId, '_dorna_group_id', $groupId);
            }

            $reported = $this->product_links->report(array($this->writer->link_payload($target, $data, $groupId)));
            if (is_wp_error($reported)) {
                return new WP_Error('product_link_report_failed', __('کالا در سایت بروزرسانی شد، اما ثبت اتصال در درنا انجام نشد؛ دوباره تلاش کنید.', 'wp-dorna'));
            }
        }

        return true;
    }
}
