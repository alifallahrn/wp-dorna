<?php

namespace WPDorna\Publish;

use WP_Error;
use WPDorna\Support\Logger;

/**
 * Global WooCommerce attributes for Dorna's varieties. Global (pa_*) rather than local ones so the
 * storefront can filter by colour/size, and the variation key is a stable ASCII taxonomy name.
 *
 * WooCommerce registers attribute taxonomies on init; a new attribute created mid-request is not
 * registered yet, so it is registered here before inserting terms (otherwise wp_insert_term fails).
 */
class AttributeFactory
{
    /** @var array<string, array<string, mixed>> */
    private static $cache = array();

    private $logger;

    public function __construct(Logger $logger)
    {
        $this->logger = $logger;
    }

    /**
     * @param string   $label  Persian variety name ("رنگ")
     * @param string[] $values Persian values ("مشکی", "سفید")
     * @return array{taxonomy: string, id: int, name: string, terms: array<string, int>, slugs: array<string, string>}|WP_Error
     */
    public function ensure($label, array $values)
    {
        $label = trim((string) $label);
        $key   = AttributeSlug::normalize($label);

        if ($label === '' || $key === '') {
            return new WP_Error('variety', 'اسم تنوع خالی است.');
        }

        if (isset(self::$cache[$key])) {
            return $this->withTerms(self::$cache[$key], $values);
        }

        $attribute = $this->findByLabel($key);
        $taxonomy  = '';
        $id        = 0;

        if ($attribute) {
            $id       = (int) $attribute->attribute_id;
            $taxonomy = wc_attribute_taxonomy_name($attribute->attribute_name);
        } else {
            $slug = AttributeSlug::forName($label);

            if (taxonomy_exists(wc_attribute_taxonomy_name($slug))) {
                $slug .= '-' . substr(md5($key . microtime(true)), 0, 4);
            }

            $created = wc_create_attribute(array(
                'name'         => $label,
                'slug'         => $slug,
                'type'         => 'select',
                'order_by'     => 'menu_order',
                'has_archives' => false,
            ));

            if (is_wp_error($created)) {
                return $created;
            }

            // The list of attributes is cached; the next page must see the new one.
            delete_transient('wc_attribute_taxonomies');

            $id       = (int) $created;
            $taxonomy = wc_attribute_taxonomy_name($slug);
        }

        if (!taxonomy_exists($taxonomy)) {
            register_taxonomy($taxonomy, array('product'), array(
                'hierarchical'      => false,
                'label'             => $label,
                'public'            => false,
                'show_ui'           => false,
                'query_var'         => true,
                'rewrite'           => false,
                'show_in_nav_menus' => false,
            ));
        }

        $entry = array(
            'taxonomy' => $taxonomy,
            'id'       => $id,
            'name'     => $label,
            'terms'    => array(),
            'slugs'    => array(),
        );

        self::$cache[$key] = $entry;

        return $this->withTerms($entry, $values);
    }

    /**
     * @param array<string, mixed> $entry
     * @param string[]             $values
     * @return array<string, mixed>|WP_Error
     */
    private function withTerms(array $entry, array $values)
    {
        $taxonomy = (string) $entry['taxonomy'];

        foreach ($values as $value) {
            $value = trim((string) $value);

            if ($value === '' || isset($entry['terms'][$value])) {
                continue;
            }

            $term = term_exists($value, $taxonomy);

            if (!$term) {
                $term = wp_insert_term($value, $taxonomy);
            }

            if (is_wp_error($term) || !is_array($term)) {
                $this->logger->warning('مقدار ویژگی برای سایت ساخته نشد.', array('variety' => $entry['name'], 'value' => $value));

                continue;
            }

            $termId = (int) ($term['term_id'] ?? 0);
            $termObject = $termId > 0 ? get_term($termId, $taxonomy) : null;

            if (!$termObject || is_wp_error($termObject)) {
                continue;
            }

            $entry['terms'][$value] = $termId;
            $entry['slugs'][$value] = (string) $termObject->slug;
        }

        self::$cache[AttributeSlug::normalize($entry['name'])] = $entry;

        return $entry;
    }

    /**
     * @return object|null {attribute_id, attribute_name, attribute_label}
     */
    private function findByLabel($key)
    {
        $attributes = wc_get_attribute_taxonomies();

        foreach ((array) $attributes as $attribute) {
            if (AttributeSlug::normalize($attribute->attribute_label) === $key) {
                return $attribute;
            }
        }

        return null;
    }
}
