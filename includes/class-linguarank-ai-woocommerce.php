<?php
/**
 * WooCommerce product and variation synchronization.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class LinguaRank_AI_WooCommerce {
    public static function sync($source_id, $translation_id, $source_language, $language, $translate) {
        $source = get_post(absint($source_id));
        if (!$source || $source->post_type !== 'product') {
            return array('variations' => 0);
        }
        self::copy_product_meta($source_id, $translation_id);
        if (!is_callable($translate)) {
            return array('variations' => 0);
        }
        foreach (array('_purchase_note', '_button_text') as $text_meta_key) {
            $value = (string) get_post_meta(absint($source_id), $text_meta_key, true);
            if ($value !== '') {
                update_post_meta(absint($translation_id), $text_meta_key, wp_slash(call_user_func($translate, $value, $source_language, $language, 'WooCommerce product text')));
            }
        }
        self::translate_custom_attributes($source_id, $translation_id, $source_language, $language, $translate);
        $variation_ids = get_posts(array(
            'post_type' => 'product_variation',
            'post_parent' => absint($source_id),
            'post_status' => array('publish', 'private', 'draft'),
            'numberposts' => -1,
            'orderby' => array('menu_order' => 'ASC', 'ID' => 'ASC'),
            'fields' => 'ids',
            'lang' => '',
        ));
        $count = 0;
        foreach ($variation_ids as $source_variation_id) {
            $target_variation_id = self::find_target_variation($translation_id, $source_variation_id);
            $variation = get_post($source_variation_id);
            if (!$variation) {
                continue;
            }
            $description = (string) $variation->post_excerpt;
            if ($description !== '' && is_callable($translate)) {
                $description = (string) call_user_func($translate, $description, $source_language, $language, 'WooCommerce variation description');
            }
            $post_data = array(
                'post_type' => 'product_variation',
                'post_status' => $variation->post_status,
                'post_parent' => absint($translation_id),
                'post_author' => absint($variation->post_author),
                'menu_order' => absint($variation->menu_order),
                'post_title' => $variation->post_title,
                'post_excerpt' => $description,
            );
            if ($target_variation_id) {
                $post_data['ID'] = $target_variation_id;
                $result = wp_update_post(wp_slash($post_data), true);
            } else {
                $result = wp_insert_post(wp_slash($post_data), true);
            }
            if (is_wp_error($result)) {
                continue;
            }
            $target_variation_id = absint($result);
            update_post_meta($target_variation_id, '_linguarank_ai_source_variation_id', absint($source_variation_id));
            self::remember_target_variation($translation_id, $source_variation_id, $target_variation_id);
            self::copy_variation_meta($source_variation_id, $target_variation_id);
            self::map_variation_attributes($target_variation_id, $language);
            $count++;
        }

        return array('variations' => $count);
    }

    private static function find_target_variation($translation_id, $source_variation_id) {
        $map = get_post_meta(absint($translation_id), '_linguarank_ai_variation_map', true);
        $mapped_id = is_array($map) ? absint($map[absint($source_variation_id)] ?? 0) : 0;
        if ($mapped_id && absint(wp_get_post_parent_id($mapped_id)) === absint($translation_id)) {
            return $mapped_id;
        }

        $ids = get_posts(array(
            'post_type' => 'product_variation',
            'post_parent' => absint($translation_id),
            'post_status' => 'any',
            'numberposts' => -1,
            'fields' => 'ids',
            'lang' => '',
        ));
        foreach ($ids as $variation_id) {
            if (absint(get_post_meta($variation_id, '_linguarank_ai_source_variation_id', true)) === absint($source_variation_id)) {
                self::remember_target_variation($translation_id, $source_variation_id, $variation_id);
                return absint($variation_id);
            }
        }

        return 0;
    }

    private static function remember_target_variation($translation_id, $source_variation_id, $target_variation_id) {
        $map = get_post_meta(absint($translation_id), '_linguarank_ai_variation_map', true);
        $map = is_array($map) ? $map : array();
        $map[absint($source_variation_id)] = absint($target_variation_id);
        update_post_meta(absint($translation_id), '_linguarank_ai_variation_map', $map);
    }

    private static function copy_product_meta($source_id, $translation_id) {
        $keys = array('_regular_price', '_sale_price', '_price', '_sale_price_dates_from', '_sale_price_dates_to', '_stock', '_stock_status', '_manage_stock', '_backorders', '_sold_individually', '_virtual', '_downloadable', '_downloadable_files', '_download_limit', '_download_expiry', '_weight', '_length', '_width', '_height', '_tax_status', '_tax_class', '_product_version', '_product_attributes', '_default_attributes', '_upsell_ids', '_crosssell_ids', '_featured');
        foreach ($keys as $key) {
            self::copy_meta($source_id, $translation_id, $key);
        }
        $sku = get_post_meta(absint($source_id), '_sku', true);
        if ($sku !== '') {
            update_post_meta(absint($translation_id), '_linguarank_ai_source_sku', $sku);
        }
    }

    private static function copy_variation_meta($source_id, $translation_id) {
        foreach (get_post_meta(absint($source_id)) as $key => $values) {
            if ($key === '_sku' || strpos($key, '_linguarank_ai_') === 0) {
                continue;
            }
            if (strpos($key, 'attribute_') === 0 || in_array($key, array('_regular_price', '_sale_price', '_price', '_stock', '_stock_status', '_manage_stock', '_backorders', '_virtual', '_downloadable', '_weight', '_length', '_width', '_height', '_tax_class', '_thumbnail_id'), true)) {
                delete_post_meta(absint($translation_id), $key);
                foreach ((array) $values as $value) {
                    add_post_meta(absint($translation_id), $key, wp_slash(maybe_unserialize($value)));
                }
            }
        }
    }

    private static function translate_custom_attributes($source_id, $translation_id, $source_language, $language, $translate) {
        $attributes = get_post_meta(absint($source_id), '_product_attributes', true);
        if (!is_array($attributes)) {
            return;
        }
        foreach ($attributes as &$attribute) {
            if (!is_array($attribute) || !empty($attribute['is_taxonomy'])) {
                continue;
            }
            if (!empty($attribute['name'])) {
                $attribute['name'] = call_user_func($translate, (string) $attribute['name'], $source_language, $language, 'WooCommerce custom attribute name');
            }
            if (!empty($attribute['value'])) {
                $values = array_map('trim', explode('|', (string) $attribute['value']));
                foreach ($values as &$value) {
                    $value = call_user_func($translate, $value, $source_language, $language, 'WooCommerce custom attribute value');
                }
                unset($value);
                $attribute['value'] = implode(' | ', $values);
            }
        }
        unset($attribute);
        update_post_meta(absint($translation_id), '_product_attributes', $attributes);
    }

    private static function map_variation_attributes($variation_id, $language) {
        foreach (get_post_meta(absint($variation_id)) as $key => $values) {
            if (strpos($key, 'attribute_pa_') !== 0) {
                continue;
            }
            $taxonomy = substr($key, strlen('attribute_'));
            $slug = (string) get_post_meta(absint($variation_id), $key, true);
            $term = $slug !== '' ? get_term_by('slug', $slug, $taxonomy) : false;
            if (!$term || !LinguaRank_AI_Language_Bridge::available()) {
                continue;
            }
            $translated_id = LinguaRank_AI_Language_Bridge::translated_term($term->term_id, $language);
            $translated = $translated_id ? get_term($translated_id, $taxonomy) : null;
            if ($translated && !is_wp_error($translated)) {
                update_post_meta(absint($variation_id), $key, $translated->slug);
            }
        }
    }

    private static function copy_meta($source_id, $translation_id, $key) {
        $values = get_post_meta(absint($source_id), $key, false);
        if (!$values) {
            return;
        }
        delete_post_meta(absint($translation_id), $key);
        foreach ($values as $value) {
            add_post_meta(absint($translation_id), $key, wp_slash($value));
        }
    }
}
