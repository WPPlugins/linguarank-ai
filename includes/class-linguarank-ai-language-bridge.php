<?php
/**
 * Language-provider bridge shared by Polylang and optional add-ons.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class LinguaRank_AI_Language_Bridge {
    public static function available() {
        $polylang = function_exists('pll_set_post_language')
            && function_exists('pll_get_post_language')
            && function_exists('pll_save_post_translations');

        return (bool) apply_filters('linguarank_ai_language_provider_available', $polylang);
    }

    public static function provider() {
        return sanitize_key((string) apply_filters(
            'linguarank_ai_language_provider',
            function_exists('pll_get_post_language') ? 'polylang' : ''
        ));
    }

    public static function language_codes() {
        $codes = array();
        if (function_exists('pll_languages_list')) {
            $codes = pll_languages_list(array('fields' => 'slug'));
        }

        $codes = apply_filters('linguarank_ai_language_codes', is_array($codes) ? $codes : array());

        return array_values(array_unique(array_filter(array_map('sanitize_key', (array) $codes))));
    }

    public static function post_language($post_id) {
        $language = function_exists('pll_get_post_language')
            ? (string) pll_get_post_language(absint($post_id), 'slug')
            : '';

        return sanitize_key((string) apply_filters('linguarank_ai_post_language', $language, absint($post_id)));
    }

    public static function post_translations($post_id) {
        $translations = function_exists('pll_get_post_translations')
            ? pll_get_post_translations(absint($post_id))
            : array();
        $translations = apply_filters('linguarank_ai_post_translations', is_array($translations) ? $translations : array(), absint($post_id));
        $clean = array();
        foreach ((array) $translations as $language => $translation_id) {
            $translation_id = absint($translation_id);
            if ($translation_id) {
                $clean[sanitize_key((string) $language)] = $translation_id;
            }
        }

        return $clean;
    }

    public static function set_post_language($post_id, $language) {
        $handled = false;
        if (function_exists('pll_set_post_language')) {
            pll_set_post_language(absint($post_id), sanitize_key((string) $language));
            $handled = true;
        }

        return (bool) apply_filters('linguarank_ai_set_post_language', $handled, absint($post_id), sanitize_key((string) $language));
    }

    public static function save_post_translations($translations) {
        $translations = array_map('absint', (array) $translations);
        $handled = false;
        if (function_exists('pll_save_post_translations')) {
            pll_save_post_translations($translations);
            $handled = true;
        }

        return (bool) apply_filters('linguarank_ai_save_post_translations', $handled, $translations);
    }

    public static function translated_post($post_id, $language) {
        $translated_id = function_exists('pll_get_post') ? absint(pll_get_post(absint($post_id), sanitize_key((string) $language))) : 0;

        return absint(apply_filters('linguarank_ai_translated_post', $translated_id, absint($post_id), sanitize_key((string) $language)));
    }

    public static function term_language($term_id) {
        $language = function_exists('pll_get_term_language') ? (string) pll_get_term_language(absint($term_id), 'slug') : '';

        return sanitize_key((string) apply_filters('linguarank_ai_term_language', $language, absint($term_id)));
    }

    public static function term_translations($term_id) {
        $translations = function_exists('pll_get_term_translations') ? pll_get_term_translations(absint($term_id)) : array();

        return (array) apply_filters('linguarank_ai_term_translations', is_array($translations) ? $translations : array(), absint($term_id));
    }

    public static function set_term_language($term_id, $language) {
        $handled = false;
        if (function_exists('pll_set_term_language')) {
            pll_set_term_language(absint($term_id), sanitize_key((string) $language));
            $handled = true;
        }

        return (bool) apply_filters('linguarank_ai_set_term_language', $handled, absint($term_id), sanitize_key((string) $language));
    }

    public static function save_term_translations($translations) {
        $translations = array_map('absint', (array) $translations);
        $handled = false;
        if (function_exists('pll_save_term_translations')) {
            pll_save_term_translations($translations);
            $handled = true;
        }

        return (bool) apply_filters('linguarank_ai_save_term_translations', $handled, $translations);
    }

    public static function translated_term($term_id, $language) {
        $translated_id = function_exists('pll_get_term') ? absint(pll_get_term(absint($term_id), sanitize_key((string) $language))) : 0;

        return absint(apply_filters('linguarank_ai_translated_term', $translated_id, absint($term_id), sanitize_key((string) $language)));
    }
}
