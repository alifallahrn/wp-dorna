<?php

namespace WPDorna\Publish;

use Throwable;
use WC_Data_Exception;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_Error;
use WPDorna\Support\Logger;
use WPDorna\Sync\ProductWriter;

/**
 * Turns Dorna's publish payload into WooCommerce products.
 *
 *  - simple   -> WC_Product_Simple (draft)
 *  - variable -> WC_Product_Variable + one WC_Product_Variation per Dorna member
 *
 * Dorna's "variant" model is a flat set of independent products with their own SKU, price and stock,
 * so a group maps 1:1 to a variable product and every variation keeps its own SKU (the minute sync
 * keeps updating them by SKU afterwards).
 *
 * Images from Dorna's publish sheet are already uploaded to the media library (media.upload) and
 * arrive as attachment ids: featured/gallery for the product and one per variation. If the payload
 * carries no image, the site's own images are left untouched. Content only changes when Dorna pushes it.
 */
class ProductPublisher
{
    const META_PRODUCT = '_dorna_product_id';
    const META_GROUP   = '_dorna_group_id';

    /** هنگام ساخت/به‌روزرسانی از سمت درنا، خبر دادن وضعیت به درنا لازم نیست. */
    public static $quiet = false;

    private $writer;
    private $attributes;
    private $logger;

    public function __construct(ProductWriter $writer, AttributeFactory $attributes, Logger $logger)
    {
        $this->writer     = $writer;
        $this->attributes = $attributes;
        $this->logger     = $logger;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|WP_Error
     */
    public function publish(array $payload)
    {
        $kind     = isset($payload['kind']) && $payload['kind'] === 'variable' ? 'variable' : 'simple';
        $content  = isset($payload['content']) && is_array($payload['content']) ? $payload['content'] : array();
        $items    = isset($payload['items']) && is_array($payload['items']) ? $payload['items'] : array();
        $subject  = isset($payload['subject']) && is_array($payload['subject']) ? $payload['subject'] : array();
        $subjectId = (int) ($subject['id'] ?? 0);
        $name     = trim(strip_tags((string) ($content['name'] ?? '')));
        $options = isset($payload['options']) && is_array($payload['options']) ? $payload['options'] : array();
        $requestedStatus = isset($options['status']) && in_array($options['status'], array('draft', 'publish', 'keep'), true)
            ? $options['status']
            : 'keep';

        if ($name === '') {
            return new WP_Error('name', 'اسم کالا خالی است.');
        }

        if ($items === array()) {
            return new WP_Error('items', 'این کالا هیچ مدلی ندارد.');
        }

        $tags = $this->validateTags($payload);
        if (is_wp_error($tags)) {
            return $tags;
        }

        self::$quiet = true;

        try {
            return $kind === 'variable'
                ? $this->publishVariable($payload, $name, $items, $subjectId, $requestedStatus)
                : $this->publishSimple($payload, $name, $items, $subjectId, $requestedStatus);
        } catch (Throwable $e) {
            $this->logger->error('انتشار کالا در سایت انجام نشد.', array('subject' => $subjectId, 'reason' => $e->getMessage()));

            return new WP_Error('publish_failed', 'ساخت کالا در سایت انجام نشد: ' . $e->getMessage());
        } finally {
            self::$quiet = false;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>|WP_Error
     */
    private function publishSimple(array $payload, $name, array $items, $subjectId, $requestedStatus)
    {
        $item = (array) reset($items);
        $product = $this->findProductByDornaId($subjectId);

        if (!$product && !empty($item['sku'])) {
            $product = $this->findProductBySku((string) $item['sku']);
        }

        if ($product && (get_post_meta($product->get_id(), ProductWriter::META_DISCONNECTED, true) === '1'
            || in_array((int) $subjectId, array_map('intval', (array) get_post_meta($product->get_id(), ProductWriter::META_EXCLUDED_PRODUCTS, true)), true))) {
            return new WP_Error('disconnected', 'این کد متعلق به کالایی است که اتصالش قطع شده؛ ابتدا اتصال را در سایت برقرار کنید.');
        }

        if ($product && !$product->is_type('simple')) {
            return new WP_Error('exists', 'این کالا در سایت به شکل دیگری ساخته شده؛ اول آن را بررسی کنید.');
        }

        $isNew = !$product;

        if (! $product) {
            $product = new WC_Product_Simple();
        }

        $this->setRequestedStatus($product, $requestedStatus, $isNew);

        $this->applyContent($product, $payload);
        $product->set_name($name);

        if (!empty($item['sku'])) {
            try {
                $product->set_sku((string) $item['sku']);
            } catch (WC_Data_Exception $e) {
                return new WP_Error('sku', 'کد کالا در سایت تکراری است: ' . $item['sku']);
            }
        }

        $this->writer->fill($product, $item, get_woocommerce_currency());
        $featured = $this->applyImages($product, $payload);

        if ($featured === 0 && !empty($item['image'])) {
            $fallback = $this->imageId($item['image']);

            if ($fallback > 0) {
                $product->set_image_id($fallback);
            }
        }

        try {
            $product->save();
        } catch (WC_Data_Exception $e) {
            return new WP_Error('save', $e->getMessage());
        }

        $tagsResult = $this->applyTags($product, $payload);
        if (is_wp_error($tagsResult)) {
            return $tagsResult;
        }
        $this->applyCategory($product, $payload);
        update_post_meta($product->get_id(), self::META_PRODUCT, $subjectId);
        $this->clearTransients($product->get_id());

        return array(
            'product_id'    => (int) $product->get_id(),
            'variation_id'  => null,
            'variation_ids' => array(),
            'status'        => $product->get_status(),
            'edit_url'      => $this->editUrl($product->get_id()),
            'view_url'      => $this->viewUrl($product->get_id()),
            'preview_url'   => $this->previewUrl($product->get_id()),
            'permalink'     => get_permalink($product->get_id()),
            'images'        => $this->imagesCount($product->get_id()),
            'skipped'       => array(),
            'created'       => $isNew,
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>|WP_Error
     */
    private function publishVariable(array $payload, $name, array $items, $groupId, $requestedStatus)
    {
        foreach ($items as $item) {
            $sku = trim((string) ($item['sku'] ?? ''));
            $existingId = $sku !== '' ? wc_get_product_id_by_sku($sku) : 0;
            if ($existingId && (get_post_meta($existingId, ProductWriter::META_DISCONNECTED, true) === '1'
                || in_array((int) ($item['product_id'] ?? 0), array_map('intval', (array) get_post_meta($existingId, ProductWriter::META_EXCLUDED_PRODUCTS, true)), true))) {
                return new WP_Error('disconnected', 'کد یکی از مدل ها متعلق به کالایی است که اتصالش قطع شده؛ ابتدا اتصال را در سایت برقرار کنید.');
            }
        }
        $varieties        = isset($payload['varieties']) && is_array($payload['varieties']) ? $payload['varieties'] : array();
        $variationManaged = !empty($payload['images']['variation_managed']);
        $parent           = $this->findProductByGroup($groupId);
        $isNew     = !$parent;

        if ($parent && !$parent->is_type('variable')) {
            return new WP_Error('exists', 'این کالا در سایت ساده ساخته شده؛ برای تبدیل به چندرنگ اول پیش‌نویس قبلی را حذف کنید.');
        }

        if (! $parent) {
            $parent = new WC_Product_Variable();
        }

        $delayPublish = $requestedStatus === 'publish' && ($isNew || $parent->get_status() !== 'publish');
        $this->setRequestedStatus($parent, $delayPublish ? 'draft' : $requestedStatus, $isNew);

        $this->applyContent($parent, $payload);
        $parent->set_name($name);
        $parent->set_manage_stock(false);

        $labels   = array();
        $attrData = array();

        foreach ($varieties as $position => $variety) {
            $label  = trim((string) ($variety['name'] ?? ''));
            $values = isset($variety['values']) && is_array($variety['values']) ? $variety['values'] : array();
            $made   = $this->attributes->ensure($label, $values);

            if (is_wp_error($made)) {
                return $made;
            }

            if (empty($made['terms'])) {
                continue;
            }

            $attribute = new WC_Product_Attribute();
            $attribute->set_id((int) $made['id']);
            $attribute->set_name($made['taxonomy']);
            $attribute->set_options(array_values($made['terms']));
            $attribute->set_position((int) $position);
            $attribute->set_visible(true);
            $attribute->set_variation(true);

            $attrData[$label] = array(
                'attribute' => $attribute,
                'taxonomy'  => $made['taxonomy'],
                'slugs'     => $made['slugs'],
            );
            $labels[] = $label;
        }

        if ($attrData === array()) {
            return new WP_Error('varieties', 'قیمت و ویژگی‌های این کالا خوانده نشد.');
        }

        $parent->set_attributes(array_map(function ($row) {
            return $row['attribute'];
        }, $attrData));

        $this->applyImages($parent, $payload);

        try {
            $parentId = $parent->save();
        } catch (WC_Data_Exception $e) {
            return new WP_Error('save', $e->getMessage());
        }

        $tagsResult = $this->applyTags($parent, $payload);
        if (is_wp_error($tagsResult)) {
            return $tagsResult;
        }
        $this->applyCategory($parent, $payload);

        update_post_meta($parentId, self::META_GROUP, $groupId);

        $skipped = array();
        $map     = array();

        foreach ($items as $item) {
            $dornaProductId = (int) ($item['product_id'] ?? 0);
            $sku            = trim((string) ($item['sku'] ?? ''));
            $values         = isset($item['values']) && is_array($item['values']) ? $item['values'] : array();

            $variationAttrs = array();

            foreach ($attrData as $label => $row) {
                $value = isset($values[$label]) ? (string) $values[$label] : '';

                if ($value === '' || !isset($row['slugs'][$value])) {
                    $variationAttrs = array();
                    break;
                }

                $variationAttrs[$row['taxonomy']] = $row['slugs'][$value];
            }

            if ($variationAttrs === array()) {
                $skipped[] = array('product_id' => $dornaProductId, 'sku' => $sku, 'reason' => 'نامشخص');
                continue;
            }

            $variation = $this->findVariation($parentId, $dornaProductId, $sku);

            if (is_wp_error($variation)) {
                $skipped[] = array('product_id' => $dornaProductId, 'sku' => $sku, 'reason' => $variation->get_error_message());
                continue;
            }

            if (! $variation) {
                $variation = new WC_Product_Variation();
                $variation->set_parent_id($parentId);
                $variation->set_status('publish');
            }

            $variation->set_attributes($variationAttrs);

            $variationImage = $this->imageId(isset($item['image']) ? $item['image'] : 0);

            if ($variationImage > 0) {
                $variation->set_image_id($variationImage);
            } elseif ($variationManaged) {
                $variation->set_image_id(0);
            }

            if ($sku !== '') {
                try {
                    $variation->set_sku($sku);
                } catch (WC_Data_Exception $e) {
                    $skipped[] = array('product_id' => $dornaProductId, 'sku' => $sku, 'reason' => 'کد تکراری');
                    continue;
                }
            }

            $this->writer->fill($variation, $item, get_woocommerce_currency());

            try {
                $variation->save();
            } catch (WC_Data_Exception $e) {
                $skipped[] = array('product_id' => $dornaProductId, 'sku' => $sku, 'reason' => $e->getMessage());
                continue;
            }

            update_post_meta($variation->get_id(), self::META_PRODUCT, $dornaProductId);
            update_post_meta($variation->get_id(), self::META_GROUP, $groupId);

            if ($dornaProductId > 0) {
                $map[$dornaProductId] = (int) $variation->get_id();
            }
        }

        if ($delayPublish) {
            $parent = wc_get_product($parentId);
            if ($parent) {
                $parent->set_status('publish');
                $parent->save();
            }
        }

        // Rebuild the price/stock lookup table of the variable product.
        if (class_exists('WC_Product_Variable')) {
            WC_Product_Variable::sync($parentId);
        }

        $this->clearTransients($parentId);

        $parent = wc_get_product($parentId);

        return array(
            'product_id'    => (int) $parentId,
            'variation_id'  => null,
            'variation_ids' => $map,
            'status'        => $parent ? $parent->get_status() : 'draft',
            'edit_url'      => $this->editUrl($parentId),
            'view_url'      => $this->viewUrl($parentId),
            'preview_url'   => $this->previewUrl($parentId),
            'permalink'     => get_permalink($parentId),
            'images'        => $this->imagesCount($parentId),
            'skipped'       => $skipped,
            'created'       => $isNew,
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|WP_Error
     */
    public function stock(array $payload)
    {
        $parent = (int) ($payload['woo_product_id'] ?? 0);
        $variation = (int) ($payload['woo_variation_id'] ?? 0);
        $id = $variation > 0 ? $variation : $parent;
        $product = $id > 0 ? wc_get_product($id) : false;
        if (!$product || ($variation > 0 && (int) $product->get_parent_id() !== $parent)
            || (int) $product->get_meta(ProductWriter::META_PRODUCT, true) !== (int) ($payload['dorna_product_id'] ?? 0)) {
            return new WP_Error('stock_product', 'اتصال این کالا در سایت پیدا نشد.');
        }
        $mode = (string) ($payload['mode'] ?? '');
        $stock = $payload['stock'] ?? null;
        $actual = $payload['actual_stock'] ?? null;
        if (!in_array($mode, array('manual', 'automatic'), true) || !is_int($stock) || !is_int($actual) || $stock < 0 || $stock > $actual) {
            return new WP_Error('stock_invalid', 'موجودی وارد شده معتبر نیست.');
        }
        $pending = $this->writer->pending_invoice_product_ids();
        if (isset($pending[$id])) {
            return new WP_Error('stock_pending', 'سفارش ثبت نشده در درنا وجود دارد؛ بعد از انتقال سفارش دوباره تلاش کنید.');
        }
        $product->update_meta_data('_dorna_manual_stock', $mode === 'manual' ? '1' : '0');
        $product->set_manage_stock(true);
        $product->set_stock_quantity($stock);
        $product->save();
        return array('stock' => $stock, 'mode' => $mode);
    }

    public function details(array $payload)
    {
        $wooId = (int) ($payload['woo_product_id'] ?? 0);
        $product = $wooId > 0 ? wc_get_product($wooId) : false;

        if (!$product) {
            return new WP_Error('not_found', 'این محصول در سایت پیدا نشد.');
        }

        $stocks = array();
        $targets = $product->is_type('variable') ? $product->get_children() : array($wooId);
        foreach ($targets as $targetId) {
            $target = wc_get_product($targetId);
            if ($target) {
                $dornaId = (int) $target->get_meta(ProductWriter::META_PRODUCT, true);
                if ($dornaId > 0) {
                    $stocks[$dornaId] = array('stock' => $target->get_stock_quantity(), 'manual' => $target->get_meta('_dorna_manual_stock', true) === '1');
                }
            }
        }
        $tags = wp_get_post_terms($wooId, 'product_tag', array('fields' => 'names'));

        return array_merge(is_wp_error($tags) ? array() : array('tags' => array_values($tags)), array(
            'stocks'          => $stocks,
            'woo_product_id'  => (int) $wooId,
            'name'            => $product->get_name(),
            'description'     => $product->get_description(),
            'short_description' => $product->get_short_description(),
            'status'          => $product->get_status(),
            'edit_url'        => $this->editUrl($wooId),
            'view_url'        => $this->viewUrl($wooId),
            'preview_url'     => $this->previewUrl($wooId),
            'permalink'       => get_permalink($wooId),
            'preview_url'     => $this->previewUrl($wooId),
            'images_count'    => $this->imagesCount($wooId),
            'regular_price'   => $product->get_regular_price(),
            'sale_price'      => $product->get_sale_price(),
            'price'           => $product->get_price(),
        ));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function statuses(array $payload)
    {
        $ids = isset($payload['ids']) && is_array($payload['ids']) ? $payload['ids'] : array();
        $out = array();

        foreach (array_slice($ids, 0, 100) as $id) {
            $id = (int) $id;
            $post = $id > 0 ? get_post($id) : null;

            if (!$post) {
                continue;
            }

            $out[] = array(
                'woo_product_id' => $id,
                'status'         => $post->post_status,
                'images_count'   => $this->imagesCount($id),
                'edit_url'       => $this->editUrl($id),
            );
        }

        return array('items' => $out);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function validateTags(array $payload)
    {
        if (!array_key_exists('tags', $payload)) {
            return null;
        }
        if (!is_array($payload['tags']) || count($payload['tags']) > 30) {
            return new WP_Error('tags', 'برچسب های کالا معتبر نیستند.');
        }
        $tags = array();
        foreach ($payload['tags'] as $tag) {
            if (!is_string($tag)) {
                return new WP_Error('tags', 'برچسب های کالا معتبر نیستند.');
            }
            $tag = trim(sanitize_text_field($tag));
            if ($tag === '' || strlen($tag) > 400) {
                return new WP_Error('tags', 'برچسب های کالا معتبر نیستند.');
            }
            if (!in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
        }
        return $tags;
    }

    private function applyTags(WC_Product $product, array $payload)
    {
        $tags = $this->validateTags($payload);
        if ($tags === null || is_wp_error($tags)) {
            return $tags;
        }
        $result = wp_set_object_terms($product->get_id(), $tags, 'product_tag', false);
        return is_wp_error($result) ? $result : true;
    }

    private function applyContent(WC_Product $product, array $payload)
    {
        $content = isset($payload['content']) && is_array($payload['content']) ? $payload['content'] : array();
        $updating = isset($payload['mode']) && $payload['mode'] === 'update';

        // توضیح خالی در ویرایش یعنی «دست نزن»، وگرنه توضیحی که در ووکامرس نوشته شده پاک می‌شد.
        if (array_key_exists('description', $content) && $content['description'] !== null && !($updating && trim((string) $content['description']) === '')) {
            $product->set_description(wp_kses_post((string) $content['description']));
        }

        if (array_key_exists('short_description', $content) && $content['short_description'] !== null && !($updating && trim((string) $content['short_description']) === '')) {
            $product->set_short_description(wp_kses_post((string) $content['short_description']));
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function applyCategory(WC_Product $product, array $payload)
    {
        $category = isset($payload['category']) && is_array($payload['category']) ? $payload['category'] : array();
        $name     = trim(strip_tags((string) ($category['name'] ?? '')));
        $parent   = trim(strip_tags((string) ($category['parent'] ?? '')));

        if ($name === '') {
            return;
        }

        $parentId = 0;

        if ($parent !== '') {
            $parentTerm = term_exists($parent, 'product_cat');

            if (!$parentTerm) {
                $parentTerm = wp_insert_term($parent, 'product_cat');
            }

            if (!is_wp_error($parentTerm) && is_array($parentTerm)) {
                $parentId = (int) $parentTerm['term_id'];
            }
        }

        $term = term_exists($name, 'product_cat');

        if (!$term) {
            $term = wp_insert_term($name, 'product_cat', $parentId > 0 ? array('parent' => $parentId) : array());
        }

        if (is_wp_error($term) || !is_array($term)) {
            return;
        }

        wp_set_object_terms($product->get_id(), array((int) $term['term_id']), 'product_cat');
    }

    /**
     * @return WC_Product|false
     */
    private function findProductByDornaId($dornaId)
    {
        if ($dornaId <= 0) {
            return false;
        }

        $ids = get_posts(array(
            'post_type'      => 'product',
            'post_status'    => 'any',
            'numberposts'    => 1,
            'fields'         => 'ids',
            'meta_key'       => self::META_PRODUCT,
            'meta_value'     => (string) $dornaId,
            'no_found_rows'  => true,
            'suppress_filters' => true,
        ));

        return $ids ? wc_get_product((int) $ids[0]) : false;
    }

    /**
     * @return WC_Product_Variable|WC_Product|false
     */
    private function findProductByGroup($groupId)
    {
        if ($groupId <= 0) {
            return false;
        }

        $ids = get_posts(array(
            'post_type'      => 'product',
            'post_status'    => 'any',
            'numberposts'    => 1,
            'fields'         => 'ids',
            'meta_key'       => self::META_GROUP,
            'meta_value'     => (string) $groupId,
            'no_found_rows'  => true,
            'suppress_filters' => true,
        ));

        return $ids ? wc_get_product((int) $ids[0]) : false;
    }

    /**
     * @return WC_Product|false
     */
    private function findProductBySku($sku)
    {
        $id = wc_get_product_id_by_sku($sku);

        return $id ? wc_get_product($id) : false;
    }

    /**
     * @return WC_Product_Variation|WP_Error|null
     */
    private function findVariation($parentId, $dornaProductId, $sku)
    {
        if ($dornaProductId > 0) {
            $ids = get_posts(array(
                'post_type'      => 'product_variation',
                'post_status'    => 'any',
                'post_parent'    => $parentId,
                'numberposts'    => 1,
                'fields'         => 'ids',
                'meta_key'       => self::META_PRODUCT,
                'meta_value'     => (string) $dornaProductId,
                'no_found_rows'  => true,
                'suppress_filters' => true,
            ));

            if ($ids) {
                $variation = wc_get_product((int) $ids[0]);

                return $variation ? $variation : null;
            }
        }

        if ($sku !== '') {
            $skuId = wc_get_product_id_by_sku($sku);

            if ($skuId) {
                $product = wc_get_product($skuId);

                if ($product && $product->is_type('variation') && (int) $product->get_parent_id() === (int) $parentId) {
                    return $product;
                }

                return new WP_Error('sku_exists', 'کد از قبل در سایت هست');
            }
        }

        return null;
    }

    /**
     * Featured + gallery ids from Dorna. The attachment must be an image on this site.
     * No image in the payload = leave whatever the seller already has in WooCommerce.
     *
     * @param array<string, mixed> $payload
     * @return int featured attachment id (0 when none)
     */
    private function applyImages(WC_Product $product, array $payload)
    {
        $images   = isset($payload['images']) && is_array($payload['images']) ? $payload['images'] : array();
        $managed  = !empty($images['managed']);
        $featured = $this->imageId(isset($images['featured']) ? $images['featured'] : 0);

        if ($featured > 0) {
            $product->set_image_id($featured);
        } elseif ($managed) {
            $product->set_image_id(0);
        }

        $gallery = array();

        foreach ((array) (isset($images['gallery']) ? $images['gallery'] : array()) as $id) {
            $id = $this->imageId($id);

            if ($id > 0) {
                $gallery[] = $id;
            }
        }

        if ($gallery !== array()) {
            $product->set_gallery_image_ids(array_values(array_unique($gallery)));
        } elseif ($managed) {
            $product->set_gallery_image_ids(array());
        }

        return $featured;
    }

    /** Only a real image attachment on this site is accepted. */
    private function imageId($id)
    {
        $id = (int) $id;

        return $id > 0 && get_post_type($id) === 'attachment' && wp_attachment_is_image($id) ? $id : 0;
    }

    private function editUrl($id)
    {
        return admin_url('post.php?post=' . (int) $id . '&action=edit');
    }

    private function viewUrl($id)
    {
        $permalink = get_permalink($id);

        return $permalink ? $permalink : home_url('/?p=' . (int) $id);
    }

    private function previewUrl($id)
    {
        if (! in_array(get_post_status($id), array('draft', 'pending'), true) || ! function_exists('get_preview_post_link')) {
            return null;
        }

        return get_preview_post_link((int) $id);
    }

    private function setRequestedStatus(WC_Product $product, $requestedStatus, $isNew)
    {
        if ($requestedStatus === 'keep' && ! $isNew) {
            return;
        }

        $product->set_status($requestedStatus === 'publish' ? 'publish' : 'draft');
    }

    private function imagesCount($id)
    {
        $count = has_post_thumbnail($id) ? 1 : 0;
        $gallery = (string) get_post_meta($id, '_product_image_gallery', true);

        if ($gallery !== '') {
            $count += count(array_filter(array_map('intval', explode(',', $gallery))));
        }

        return $count;
    }

    private function clearTransients($id)
    {
        if (function_exists('wc_delete_product_transients')) {
            wc_delete_product_transients($id);
        }
    }
}
