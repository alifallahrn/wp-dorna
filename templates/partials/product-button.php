<?php
/** @var int $product_id */
defined('ABSPATH') || exit;
$dialog_id = 'wpd-immediate-sync-' . (int) $product_id;
?>
<div class="misc-pub-section wpd wpd-box" dir="rtl" data-immediate-sync>
    <button type="button" class="wpd-btn is-small wpd-btn--block wpd-immediate-trigger" data-product-sync="<?php echo esc_attr($product_id); ?>" aria-haspopup="dialog" aria-controls="<?php echo esc_attr($dialog_id); ?>">
        <svg class="wpd-immediate-trigger__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M19 8a7 7 0 0 0-12-2L5 8m0 0V4m0 4h4m-4 8a7 7 0 0 0 12 2l2-2m0 0v4m0-4h-4" stroke-linecap="round" stroke-linejoin="round"/></svg>
        <?php esc_html_e('بروزرسانی فوری از درنا', 'wp-dorna'); ?>
    </button>
    <dialog id="<?php echo esc_attr($dialog_id); ?>" class="wpd wpd-connect-dialog wpd-immediate-dialog" data-sync-dialog aria-labelledby="<?php echo esc_attr($dialog_id); ?>-title" dir="rtl">
        <div class="wpd-connect-dialog__inner">
            <header class="wpd-connect-dialog__header">
                <div class="wpd-connect-dialog__mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M19 8a7 7 0 0 0-12-2L5 8m0 0V4m0 4h4m-4 8a7 7 0 0 0 12 2l2-2m0 0v4m0-4h-4" stroke-linecap="round" stroke-linejoin="round"/></svg></div>
                <div class="wpd-connect-dialog__heading"><h2 id="<?php echo esc_attr($dialog_id); ?>-title"><?php esc_html_e('بروزرسانی فوری از درنا', 'wp-dorna'); ?></h2><p><?php esc_html_e('قیمت و موجودی را همین حالا از درنا دریافت کنید.', 'wp-dorna'); ?></p></div>
                <button type="button" class="wpd-connect-dialog__close" data-sync-close aria-label="<?php esc_attr_e('بستن پنجره', 'wp-dorna'); ?>"><span aria-hidden="true">×</span></button>
            </header>
            <div class="wpd-connect-dialog__content">
                <div class="wpd-sync-intro" data-sync-intro>
                    <p><?php esc_html_e('قیمت و موجودی این محصول یا مدل‌های دارای کد کالا از درنا خوانده می‌شود. مدل‌های بدون کد تغییر نمی‌کنند.', 'wp-dorna'); ?></p>
                    <p class="wpd-sync-intro__notice"><?php esc_html_e('اگر در این محصول تغییری داده‌اید، ابتدا با دکمه «بروزرسانی» ووکامرس آن را ذخیره کنید. سپس دوباره روی «بروزرسانی فوری از درنا» بزنید تا قیمت و موجودی دریافت شود. پس از آن، صفحه دوباره بارگذاری می‌شود.', 'wp-dorna'); ?></p>
                </div>
                <div class="wpd-sync-result" data-sync-result role="status" aria-live="polite" hidden>
                    <strong data-sync-message></strong>
                    <div data-sync-summary></div>
                    <p class="wpd-connect-dialog__hint" data-sync-reload-hint hidden></p>
                </div>
                <div class="wpd-sync-conflict" data-link-conflict hidden>
                    <p data-link-details></p>
                    <p><?php esc_html_e('با تغییر اتصال، قیمت و موجودی از کالای جدید خوانده می‌شود.', 'wp-dorna'); ?></p>
                    <button type="button" class="wpd-btn" data-link-replace><?php esc_html_e('تغییر اتصال به کالای جدید', 'wp-dorna'); ?></button>
                </div>
                <div class="wpd-connect-dialog__actions" data-sync-actions>
                    <button type="button" class="wpd-btn is-primary" data-sync-confirm><?php esc_html_e('تأیید و بروزرسانی', 'wp-dorna'); ?></button>
                    <button type="button" class="wpd-btn is-ghost" data-sync-cancel><?php esc_html_e('انصراف', 'wp-dorna'); ?></button>
                </div>
            </div>
        </div>
    </dialog>
</div>
