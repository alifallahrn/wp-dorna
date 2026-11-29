<?php

namespace WPDorna\Media;

use WP_Error;
use WPDorna\Support\Logger;

/**
 * Receives a compressed image from Dorna (base64) and stores it in the WordPress media library.
 * The file is validated again here (mime + real image header + size); SVG and non-images are refused.
 */
class MediaImporter
{
    /** Decoded image cap; Dorna sends ~200-600 KB after browser compression. */
    const MAX_BYTES = 1048576;

    private $logger;

    public function __construct(Logger $logger)
    {
        $this->logger = $logger;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|WP_Error
     */
    public function upload(array $payload)
    {
        $encoded  = isset($payload['data']) ? (string) $payload['data'] : '';
        $filename = isset($payload['filename']) ? sanitize_file_name((string) $payload['filename']) : '';
        $alt      = isset($payload['alt']) ? sanitize_text_field((string) $payload['alt']) : '';
        $title    = isset($payload['title']) ? sanitize_text_field((string) $payload['title']) : '';

        if ($encoded === '' || $filename === '') {
            return new WP_Error('bad_media', 'فایل عکس خالی است.');
        }

        $binary = base64_decode($encoded, true);

        if ($binary === false || $binary === '') {
            return new WP_Error('bad_media', 'فایل عکس خوانده نشد.');
        }

        if (strlen($binary) > self::MAX_BYTES) {
            return new WP_Error('too_large', 'حجم عکس بعد از فشرده‌سازی هنوز زیاد است.');
        }

        $info = @getimagesizefromstring($binary);

        if (!is_array($info) || empty($info['mime']) || (int) $info[0] <= 0 || (int) $info[1] <= 0) {
            return new WP_Error('bad_image', 'این فایل عکس معتبر نیست.');
        }

        $allowed = array('image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/png' => 'png');

        if (!isset($allowed[$info['mime']])) {
            return new WP_Error('bad_type', 'فقط عکس JPG، PNG یا WebP قبول می‌شود.');
        }

        $ext = $allowed[$info['mime']];
        $filename = preg_replace('/\.[^.\/]+$/', '', $filename);
        $filename = ($filename !== '' ? $filename : 'dorna-image') . '.' . $ext;

        $upload = wp_upload_bits($filename, null, $binary);

        if (!empty($upload['error'])) {
            $this->logger->error('آپلود عکس درنا در رسانه سایت انجام نشد.', array('reason' => $upload['error']));

            return new WP_Error('upload_failed', 'ذخیره‌ی عکس در سایت انجام نشد.');
        }

        $attachmentId = wp_insert_attachment(array(
            'post_mime_type' => $info['mime'],
            'post_title'     => $title !== '' ? $title : $filename,
            'post_status'    => 'inherit',
        ), $upload['file']);

        if (is_wp_error($attachmentId) || !$attachmentId) {
            @unlink($upload['file']);

            return new WP_Error('attachment_failed', 'ساخت عکس در کتابخانه‌ی رسانه انجام نشد.');
        }

        require_once ABSPATH . 'wp-admin/includes/image.php';

        $metadata = wp_generate_attachment_metadata($attachmentId, $upload['file']);

        if (is_array($metadata)) {
            wp_update_attachment_metadata($attachmentId, $metadata);
        }

        if ($alt !== '') {
            update_post_meta($attachmentId, '_wp_attachment_image_alt', $alt);
        }

        // فقط عکس‌هایی که خود درنا ساخته قابل پاک‌سازی خودکارند (نه عکس‌های دستی فروشنده).
        update_post_meta($attachmentId, '_dorna_upload', 1);

        return array(
            'id'     => (int) $attachmentId,
            'url'    => (string) wp_get_attachment_url($attachmentId),
            'width'  => (int) (isset($metadata['width']) ? $metadata['width'] : $info[0]),
            'height' => (int) (isset($metadata['height']) ? $metadata['height'] : $info[1]),
            'mime'   => (string) $info['mime'],
            'bytes'  => strlen($binary),
        );
    }
}
