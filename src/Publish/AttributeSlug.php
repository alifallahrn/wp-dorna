<?php

namespace WPDorna\Publish;

use WPDorna\Support\Sku;

/**
 * Stable ASCII slug for a Dorna variety name ("رنگ" -> color, anything else -> dorna-<hash>).
 * WooCommerce attribute taxonomy names must be ASCII, while the label the seller sees stays Persian.
 * Pure (no WordPress calls) so tests/run.php can cover it.
 */
class AttributeSlug
{
    const MAP = array(
        'رنگ' => 'color',
        'سایز' => 'size',
        'اندازه' => 'size',
        'جنس' => 'material',
        'مدل' => 'model',
        'طعم' => 'flavor',
        'حافظه' => 'memory',
        'وزن' => 'weight',
        'قد' => 'height',
        'طرح' => 'design',
        'برند' => 'brand',
        'ظرفیت' => 'capacity',
        'ولتاژ' => 'voltage',
        'نوع' => 'type',
    );

    /** Trim, turn ZWNJ into a space and lowercase (digits normalized like SKU). */
    public static function normalize($name)
    {
        $name = trim((string) $name);
        $name = str_replace(array("\xE2\x80\x8C", "\xE2\x80\x8D"), ' ', $name);
        $name = preg_replace('/\s+/u', ' ', $name);

        return Sku::normalize($name);
    }

    public static function forName($name)
    {
        $key = self::normalize($name);

        if ($key === '') {
            return 'dorna-variety';
        }

        if (isset(self::MAP[$key])) {
            return self::MAP[$key];
        }

        return 'dorna-' . substr(md5($key), 0, 8);
    }
}
