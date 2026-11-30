<?php
/** @var int $parent_id @var int $variation_id @var int $dorna_id */
defined('ABSPATH') || exit;
$dialog_id = 'wpd-connect-' . (int) $parent_id . '-' . (int) $variation_id;
?>
<div class="wpd wpd-variation-link" data-variation-link data-product-id="<?php echo esc_attr($parent_id); ?>" data-variation-id="<?php echo esc_attr($variation_id); ?>" dir="rtl">
    <div class="wpd-variation-link__connected" data-connected <?php echo $dorna_id > 0 ? '' : 'hidden'; ?>>
        <span class="wpd-variation-link__state" data-variation-state><span class="wpd-variation-link__dot" aria-hidden="true"></span><?php esc_html_e('متصل به درنا', 'wp-dorna'); ?></span>
        <button type="button" class="wpd-link-disconnect" data-disconnect-variation="<?php echo esc_attr($variation_id); ?>" data-product-id="<?php echo esc_attr($parent_id); ?>" data-dorna-id="<?php echo esc_attr($dorna_id); ?>"><?php esc_html_e('قطع اتصال', 'wp-dorna'); ?></button>
    </div>
    <div class="wpd-variation-link__unconnected" data-unconnected <?php echo $dorna_id > 0 ? 'hidden' : ''; ?>>
        <button type="button" class="wpd-link-connect" data-connect-open aria-haspopup="dialog" aria-controls="<?php echo esc_attr($dialog_id); ?>">
            <span aria-hidden="true">+</span> <?php esc_html_e('اتصال به درنا', 'wp-dorna'); ?>
        </button>
    </div>
    <span class="wpd-note" data-variation-message role="status" aria-live="polite" hidden></span>
    <dialog id="<?php echo esc_attr($dialog_id); ?>" class="wpd wpd-connect-dialog" data-search-panel aria-labelledby="<?php echo esc_attr($dialog_id); ?>-title" dir="rtl">
        <div class="wpd-connect-dialog__inner">
            <header class="wpd-connect-dialog__header">
                <div class="wpd-connect-dialog__mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M10 13.5a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1.4 1.4M14 10.5a4 4 0 0 0-5.7 0l-3 3A4 4 0 1 0 11 19.2l1.4-1.4" stroke-linecap="round"/></svg></div>
                <div class="wpd-connect-dialog__heading"><h2 id="<?php echo esc_attr($dialog_id); ?>-title"><?php esc_html_e('اتصال به کالای درنا', 'wp-dorna'); ?></h2><p><?php esc_html_e('کالای موردنظر را پیدا و اتصال را تأیید کنید.', 'wp-dorna'); ?></p></div>
                <button type="button" class="wpd-connect-dialog__close" data-dialog-close aria-label="<?php esc_attr_e('بستن پنجره', 'wp-dorna'); ?>"><span aria-hidden="true">×</span></button>
            </header>
            <div class="wpd-connect-dialog__content">
                <div class="wpd-connect-dialog__step"><span>۱</span><?php esc_html_e('جست‌وجوی کالا', 'wp-dorna'); ?></div>
                <label class="wpd-connect-dialog__label" for="wpd-search-<?php echo esc_attr($dialog_id); ?>"><?php esc_html_e('نام یا کد کالا در درنا', 'wp-dorna'); ?></label>
                <div class="wpd-variation-search__bar">
                    <input id="wpd-search-<?php echo esc_attr($dialog_id); ?>" type="search" class="wpd-input" data-search-input autocomplete="off" placeholder="<?php esc_attr_e('مثلاً نام کالا یا کد آن', 'wp-dorna'); ?>" />
                    <button type="button" class="wpd-btn is-primary" data-search-submit><?php esc_html_e('جست‌وجو', 'wp-dorna'); ?></button>
                </div>
                <p class="wpd-connect-dialog__hint"><?php esc_html_e('حداقل دو حرف از نام یا کد کالا را وارد کنید.', 'wp-dorna'); ?></p>
                <p class="wpd-note wpd-connect-dialog__message" data-search-message role="status" aria-live="polite" hidden></p>
                <div class="wpd-variation-search__results" data-search-results></div>
                <div class="wpd-variation-search__selected" data-search-selection hidden>
                    <div class="wpd-connect-dialog__step"><span>۲</span><?php esc_html_e('تأیید کالای انتخاب‌شده', 'wp-dorna'); ?></div>
                    <p data-selected-label></p>
                    <p class="wpd-connect-dialog__hint"><?php esc_html_e('پس از اتصال، کد کالا ذخیره و قیمت و موجودی از درنا دریافت می‌شود.', 'wp-dorna'); ?></p>
                    <div class="wpd-connect-dialog__actions"><button type="button" class="wpd-btn is-primary" data-connect-confirm><?php esc_html_e('تأیید و اتصال', 'wp-dorna'); ?></button><button type="button" class="wpd-btn is-ghost" data-connect-cancel><?php esc_html_e('بازگشت به نتایج', 'wp-dorna'); ?></button></div>
                </div>
            </div>
        </div>
    </dialog>
</div>
