<?php

namespace WPDorna\Admin;

/**
 * "Update from Dorna" button in the product's publish box.
 */
class ProductIntegration
{
    public function register()
    {
        add_action('post_submitbox_misc_actions', array($this, 'render_button'));
        add_action('woocommerce_product_after_variable_attributes', array($this, 'render_variation_link'), 10, 3);
        add_action('woocommerce_product_options_sku', array($this, 'render_simple_link'));
    }

    public function render_button($post)
    {
        global $pagenow;

        if (!$post || $post->post_type !== 'product' || $post->post_status === 'auto-draft'
            || $pagenow === 'post-new.php' || !current_user_can('manage_woocommerce')) {
            return;
        }

        View::render('partials/product-button', array('product_id' => (int) $post->ID));
    }
    public function render_simple_link()
    {
        global $post;
        if (!$post || $post->post_type !== 'product' || !current_user_can('manage_woocommerce') || !current_user_can('edit_post', $post->ID)) {
            return;
        }
        $product = wc_get_product($post->ID);
        if (!$product || !$product->is_type('simple')) {
            return;
        }
        echo '<div class="show_if_simple wpd-simple-product-link">';
        View::render('partials/variation-link', array(
            'parent_id' => (int) $post->ID,
            'variation_id' => 0,
            'dorna_id' => (int) get_post_meta($post->ID, \WPDorna\Sync\ProductWriter::META_PRODUCT, true),
        ));
        echo '</div>';
    }

    public function render_variation_link($loop, $variationData, $variation)
    {
        if (!$variation || !current_user_can('manage_woocommerce') || !current_user_can('edit_post', $variation->post_parent)) {
            return;
        }
        $dornaId = (int) get_post_meta($variation->ID, \WPDorna\Sync\ProductWriter::META_PRODUCT, true);
        View::render('partials/variation-link', array(
            'parent_id' => (int) $variation->post_parent,
            'variation_id' => (int) $variation->ID,
            'dorna_id' => $dornaId,
        ));
    }

}
