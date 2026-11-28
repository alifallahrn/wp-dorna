<?php

namespace WPDorna\Publish;

use WPDorna\Api\Client;
use WPDorna\Support\Logger;

/**
 * Tells Dorna when a product made from Dorna is published, unpublished or deleted in WooCommerce,
 * so the badge in the product list is right without waiting for the next reconcile.
 * Only products that carry our meta are reported; nothing else on the site is ever sent.
 */
class PublishReporter
{
    const ENDPOINT = 'site/product-status';

    private $client;
    private $logger;

    public function __construct(Client $client, Logger $logger)
    {
        $this->client = $client;
        $this->logger = $logger;
    }

    public function register()
    {
        add_action('transition_post_status', array($this, 'onTransition'), 10, 3);
        add_action('before_delete_post', array($this, 'onDelete'));
    }

    /**
     * @param string   $new
     * @param string   $old
     * @param \WP_Post $post
     */
    public function onTransition($new, $old, $post)
    {
        if (!$post || $post->post_type !== 'product' || $new === $old || ProductPublisher::$quiet) {
            return;
        }

        // Dorna has no separate private state; both private and draft mean unpublished there.
        if ($new === 'private') {
            $new = 'draft';
        }

        if (!in_array($new, array('publish', 'draft', 'pending', 'trash'), true)) {
            return;
        }

        $this->report($post->ID, $new);
    }

    public function onDelete($postId)
    {
        $post = get_post($postId);

        if (!$post || $post->post_type !== 'product' || ProductPublisher::$quiet) {
            return;
        }

        if (get_post_meta($postId, ProductPublisher::META_GROUP, true) === '' && get_post_meta($postId, ProductPublisher::META_PRODUCT, true) === '') {
            return;
        }

        $this->report($postId, 'trash');
    }

    private function report($postId, $status)
    {
        $groupId    = (int) get_post_meta($postId, ProductPublisher::META_GROUP, true);
        $productId  = (int) get_post_meta($postId, ProductPublisher::META_PRODUCT, true);

        if ($groupId <= 0 && $productId <= 0) {
            return;
        }

        $images = $this->imagesCount($postId);
        $fingerprint = $status . ':' . $images;

        if ((string) get_post_meta($postId, '_dorna_reported_publish', true) === $fingerprint) {
            return;
        }

        $result = $this->client->post_data(self::ENDPOINT, array(
            'woo_product_id'   => (int) $postId,
            'dorna_product_id' => $productId > 0 ? $productId : null,
            'dorna_group_id'   => $groupId > 0 ? $groupId : null,
            'status'           => $status,
            'edit_url'         => admin_url('post.php?post=' . (int) $postId . '&action=edit'),
            'view_url'         => get_permalink($postId) ?: '',
            'images_count'     => $images,
        ));

        if (is_wp_error($result)) {
            $this->logger->warning('وضعیت انتشار کالا به درنا نرسید.', array('product' => $postId, 'reason' => $result->get_error_message()));

            return;
        }

        update_post_meta($postId, '_dorna_reported_publish', $fingerprint);
    }

    private function imagesCount($postId)
    {
        $count   = has_post_thumbnail($postId) ? 1 : 0;
        $gallery = (string) get_post_meta($postId, '_product_image_gallery', true);

        if ($gallery !== '') {
            $count += count(array_filter(array_map('intval', explode(',', $gallery))));
        }

        return $count;
    }
}
