<?php
/**
 * @var int $product_id
 */

defined('ABSPATH') || exit;
?>
<div class="misc-pub-section wpd wpd-box" dir="rtl">
    <button type="button" class="wpd-btn is-small wpd-btn--block" data-product-sync="<?php echo esc_attr($product_id); ?>">
        <?php esc_html_e('بروزرسانی از درنا', 'wp-dorna'); ?>
    </button>
    <p class="wpd-note" data-box-message role="status" aria-live="polite" hidden></p>
    <div data-link-conflict hidden>
        <p class="wpd-note" data-link-details style="white-space: pre-line"></p>
        <p class="wpd-note"><?php esc_html_e('با تغییر اتصال، قیمت و موجودی از کالای جدید خوانده می‌شود.', 'wp-dorna'); ?></p>
        <button type="button" class="wpd-btn is-small wpd-btn--block" data-link-replace><?php esc_html_e('تغییر اتصال به کالای جدید', 'wp-dorna'); ?></button>
    </div>
</div>
