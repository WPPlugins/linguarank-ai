<?php
/**
 * Extracted subsystem for LinguaRank AI.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait LinguaRank_AI_Content_Adapters_Trait {
    private function existing_translation_post($source_post, $language) {
        $translations = $this->polylang_post_translations($source_post->ID);
        $translation_post_id = !empty($translations[$language]) ? absint($translations[$language]) : 0;
        if (!$translation_post_id) {
            $translation_post_id = absint(get_post_meta($source_post->ID, $this->meta_key('post', $language), true));
        }

        $this->assert_translation_writable($translation_post_id);

        return $translation_post_id ? get_post($translation_post_id) : null;
    }

    private function assert_translation_writable($translation_post_id) {
        $translation_post_id = absint($translation_post_id);
        if ($translation_post_id && get_current_user_id() && !current_user_can('edit_post', $translation_post_id)) {
            throw new RuntimeException(esc_html($this->t('not_allowed_translate')));
        }
        if (!$translation_post_id || $this->option('manual_edit_lock', '1') !== '1') {
            return;
        }
        $translation_post = get_post($translation_post_id);
        $generated = LinguaRank_AI_Workflow::generated_fingerprint($translation_post_id);
        if (LinguaRank_AI_Workflow::is_locked($translation_post_id)
            || ($generated && $translation_post && !hash_equals($generated, $this->source_hash($translation_post)))) {
            LinguaRank_AI_Workflow::lock($translation_post_id, 'manual-edit-detected');
            throw new RuntimeException(esc_html($this->t('manual_edit_locked_error')));
        }
    }

    private function fallback_seo_payload($title, $excerpt, $language) {
        return array(
            'h1' => (string) $title,
            'breadcrumb_title' => (string) $title,
            'focus_keyphrase' => '',
            'additional_keyphrases' => array(),
            'keyword_synonyms' => array(),
            'meta_keywords' => array(),
            'title' => (string) $title,
            'meta_description' => (string) $excerpt,
            'open_graph_title' => (string) $title,
            'open_graph_description' => (string) $excerpt,
            'twitter_title' => (string) $title,
            'twitter_description' => (string) $excerpt,
            'url' => $this->sanitize_translated_slug($title, $language, $title),
        );
    }

    private function custom_meta_keys() {
        $keys = array_filter(array_map('trim', preg_split('/\R+/', (string) $this->option('custom_meta_keys_text', '')) ?: array()));

        return array_values(array_unique($keys));
    }

    private function manual_custom_meta_source_values($post_id) {
        $values = array();
        foreach ($this->custom_meta_keys() as $meta_key) {
            $raw_values = get_post_meta($post_id, $meta_key, false);
            if ($raw_values) {
                $values[$meta_key] = count($raw_values) === 1 ? maybe_unserialize($raw_values[0]) : array_map('maybe_unserialize', $raw_values);
            }
        }

        return $values;
    }

    private function acf_field_definition($selector) {
        $selector = is_string($selector) ? trim($selector) : '';
        if ($selector === '') {
            return array();
        }
        if (array_key_exists($selector, $this->acf_field_cache)) {
            return $this->acf_field_cache[$selector];
        }

        $field = array();
        if (function_exists('acf_get_field')) {
            $candidate = acf_get_field($selector);
            if (is_array($candidate)) {
                $field = $candidate;
            }
        }
        if (!$field && function_exists('get_field_object')) {
            $candidate = get_field_object($selector, false, false, false);
            if (is_array($candidate)) {
                $field = $candidate;
            }
        }

        $this->acf_field_cache[$selector] = $field;
        return $field;
    }

    private function acf_child_field_definition($field, $key, $container) {
        if (!is_array($field) || !$field) {
            return array();
        }

        $type = strtolower((string) ($field['type'] ?? ''));
        if (is_int($key) || ctype_digit((string) $key)) {
            if ($type === 'repeater') {
                return array('type' => 'group', 'sub_fields' => $field['sub_fields'] ?? array());
            }
            if ($type === 'flexible_content') {
                $layout_name = is_array($container) ? (string) ($container['acf_fc_layout'] ?? '') : '';
                foreach ((array) ($field['layouts'] ?? array()) as $layout) {
                    if (is_array($layout) && ($layout_name === '' || (string) ($layout['name'] ?? '') === $layout_name)) {
                        return array('type' => 'group', 'sub_fields' => $layout['sub_fields'] ?? array());
                    }
                }
            }
        }

        $sub_fields = (array) ($field['sub_fields'] ?? array());
        if ($type === 'flexible_content' && is_array($container)) {
            $layout_name = (string) ($container['acf_fc_layout'] ?? '');
            foreach ((array) ($field['layouts'] ?? array()) as $layout) {
                if (is_array($layout) && (string) ($layout['name'] ?? '') === $layout_name) {
                    $sub_fields = (array) ($layout['sub_fields'] ?? array());
                    break;
                }
            }
        }

        foreach ($sub_fields as $sub_field) {
            if (!is_array($sub_field)) {
                continue;
            }
            if ((string) ($sub_field['name'] ?? '') === (string) $key || (string) ($sub_field['key'] ?? '') === (string) $key) {
                return $sub_field;
            }
        }

        return array();
    }

    private function acf_value_is_service_string($value) {
        $value = trim((string) $value);
        if ($value === '' || !$this->has_translatable_text($value)) {
            return true;
        }
        if (preg_match('~^(?:https?:|mailto:|tel:|//|/|#)~i', $value) || is_email($value)) {
            return true;
        }
        if (preg_match('/^(?:field|group)_[A-Za-z0-9]+$/', $value)
            || preg_match('/^#[A-Fa-f0-9]{3,8}$/', $value)
            || preg_match('/^[A-Za-z0-9_-]+\.(?:avif|gif|jpe?g|png|svg|webp|pdf|docx?|xlsx?|zip)$/i', $value)
            || preg_match('/^[A-Za-z0-9_-]{20,}$/', $value)) {
            return true;
        }

        return false;
    }

    private function should_translate_acf_value($key, $value, $field = array()) {
        if (!is_string($value) || $this->acf_value_is_service_string($value)) {
            return false;
        }

        $type = strtolower((string) ($field['type'] ?? ''));
        if (in_array($type, array('text', 'textarea', 'wysiwyg'), true)) {
            return true;
        }
        if ($type !== '') {
            return false;
        }

        $key = strtolower((string) $key);
        if ($key === '' || strpos($key, '_') === 0) {
            return false;
        }
        if (preg_match('/(?:^|_)(?:id|ids|url|uri|href|src|link|icon|image|images|file|files|target|rel|class|classes|anchor|style|color|colour|background|layout|slug|date|time|email|phone|width|height|size)(?:_|$)/', $key)) {
            return false;
        }

        return (bool) preg_match('/(?:^|_)(?:title|subtitle|headline|heading|subheading|text|content|copy|description|summary|excerpt|caption|label|question|answer|name|position|role|quote|author|note|subnote|feature|body|lead|eyebrow|kicker|button_text|cta_text)(?:_|$)/', $key);
    }

    private function collect_acf_value_fragments($value, $value_path, $field, &$fragments, $base = array()) {
        $key = $value_path ? (string) end($value_path) : '';
        if (is_string($value)) {
            if ($this->should_translate_acf_value($key, $value, $field)) {
                $fragments[] = array_merge($base, array(
                    'value_path' => array_values($value_path),
                    'content' => $value,
                ));
            }
            return;
        }
        if (!is_array($value)) {
            return;
        }

        $type = strtolower((string) ($field['type'] ?? ''));
        if (in_array($type, array(
            'image', 'file', 'gallery', 'url', 'email', 'number', 'range', 'true_false',
            'select', 'checkbox', 'radio', 'button_group', 'date_picker', 'date_time_picker',
            'time_picker', 'color_picker', 'google_map', 'post_object', 'relationship',
            'taxonomy', 'user', 'password', 'tab', 'accordion', 'message', 'oembed',
        ), true)) {
            return;
        }

        if ($type === 'link') {
            if (isset($value['title']) && is_string($value['title'])) {
                $this->collect_acf_value_fragments(
                    $value['title'],
                    array_merge($value_path, array('title')),
                    array('type' => 'text'),
                    $fragments,
                    $base
                );
            }
            return;
        }

        foreach ($value as $child_key => $child_value) {
            if ((string) $child_key === 'acf_fc_layout' || strpos((string) $child_key, '_') === 0) {
                continue;
            }
            $child_field = $this->acf_child_field_definition($field, $child_key, is_array($child_value) ? $child_value : $value);
            $this->collect_acf_value_fragments(
                $child_value,
                array_merge($value_path, array($child_key)),
                $child_field,
                $fragments,
                $base
            );
        }
    }

    private function set_nested_array_value(&$values, $path, $value) {
        if (!is_array($values) || !is_array($path) || !$path) {
            return false;
        }

        $current =& $values;
        $last = count($path) - 1;
        foreach ($path as $index => $key) {
            if ($index === $last) {
                if (!array_key_exists($key, $current)) {
                    return false;
                }
                $current[$key] = $value;
                return true;
            }
            if (!isset($current[$key]) || !is_array($current[$key])) {
                return false;
            }
            $current =& $current[$key];
        }

        return false;
    }

    private function acf_field_source_objects($post_id) {
        if ($this->option('translate_acf', '1') !== '1' || !function_exists('get_field_objects')) {
            return array();
        }

        $objects = get_field_objects($post_id, false, true, false);
        if (!is_array($objects)) {
            return array();
        }

        $fields = array();
        foreach ($objects as $name => $field) {
            if (!is_array($field) || !array_key_exists('value', $field)) {
                continue;
            }
            $selector = (string) ($field['key'] ?? $name);
            if ($selector === '') {
                continue;
            }
            $field['name'] = (string) ($field['name'] ?? $name);
            $fields[$selector] = $field;
        }

        return $fields;
    }

    private function acf_legacy_meta_source_values($post_id) {
        if ($this->option('translate_acf', '1') !== '1') {
            return array();
        }

        $all_meta = get_post_meta($post_id);
        $values = array();
        foreach ((array) $all_meta as $meta_key => $raw_values) {
            if ($meta_key === '' || strpos($meta_key, '_') === 0) {
                continue;
            }
            $reference_key = '_' . $meta_key;
            $reference_values = $all_meta[$reference_key] ?? array();
            $reference = $reference_values ? maybe_unserialize($reference_values[0]) : '';
            if (!is_string($reference) || strpos($reference, 'field_') !== 0) {
                continue;
            }

            $values[$meta_key] = count($raw_values) === 1 ? maybe_unserialize($raw_values[0]) : array_map('maybe_unserialize', $raw_values);
            $values[$reference_key] = $reference;
        }

        return $values;
    }

    private function acf_source_values($post_id) {
        $fields = $this->acf_field_source_objects($post_id);
        if ($fields) {
            $values = array();
            foreach ($fields as $selector => $field) {
                $values[$selector] = array(
                    'name' => (string) ($field['name'] ?? ''),
                    'value' => $field['value'],
                );
            }
            return array('fields' => $values);
        }

        $legacy = $this->acf_legacy_meta_source_values($post_id);
        return $legacy ? array('legacy_meta' => $legacy) : array();
    }

    private function custom_meta_source_values($post_id) {
        $values = array();
        if ($this->option('translate_custom_meta') === '1') {
            $manual = $this->manual_custom_meta_source_values($post_id);
            if ($manual) {
                $values['manual'] = $manual;
            }
        }
        $acf = $this->acf_source_values($post_id);
        if ($acf) {
            $values['acf'] = $acf;
        }

        return $values;
    }

    private function has_translatable_custom_fields($post_id) {
        if ($this->option('translate_custom_meta') === '1' && $this->custom_meta_keys() && $this->manual_custom_meta_source_values($post_id)) {
            return true;
        }

        if ($this->option('translate_acf', '1') !== '1') {
            return false;
        }

        $fields = $this->acf_field_source_objects($post_id);
        if ($fields) {
            return true;
        }

        $legacy = $this->acf_legacy_meta_source_values($post_id);
        return (bool) $legacy;
    }

    private function translate_custom_meta_values($post_id, $source_language, $language) {
        $translated = array(
            '__linguarank_ai_manual_meta' => array(),
            '__linguarank_ai_acf_fields' => array(),
            '__linguarank_ai_acf_meta' => array(),
        );

        if ($this->option('translate_custom_meta') === '1') {
            foreach ($this->manual_custom_meta_source_values($post_id) as $meta_key => $value) {
                $translated['__linguarank_ai_manual_meta'][$meta_key] = $this->translate_custom_meta_value($value, $source_language, $language, 'custom field ' . $meta_key);
            }
        }

        if ($this->option('translate_acf', '1') !== '1') {
            return $translated;
        }

        $field_objects = $this->acf_field_source_objects($post_id);
        if ($field_objects) {
            $values = array();
            $fragments = array();
            foreach ($field_objects as $selector => $field) {
                $values[$selector] = $field['value'];
                $this->collect_acf_value_fragments($field['value'], array($selector), $field, $fragments, array('kind' => 'acf_field_value'));
            }

            $source_fragments = array();
            foreach ($fragments as $id => $fragment) {
                $source_fragments[$id] = $fragment['content'];
            }
            $translations = $source_fragments ? $this->translate_gutenberg_fragment_map($source_fragments, $source_language, $language) : array();
            foreach ($translations as $id => $value) {
                if (isset($fragments[$id])) {
                    $this->set_nested_array_value($values, $fragments[$id]['value_path'], $value);
                }
            }

            foreach ($field_objects as $selector => $field) {
                $translated['__linguarank_ai_acf_fields'][$selector] = array(
                    'name' => (string) ($field['name'] ?? ''),
                    'value' => $values[$selector],
                );
            }
            return $translated;
        }

        $legacy = $this->acf_legacy_meta_source_values($post_id);
        $fragments = array();
        foreach ($legacy as $meta_key => $value) {
            if (strpos((string) $meta_key, '_') === 0) {
                continue;
            }
            $field = $this->acf_field_definition($legacy['_' . $meta_key] ?? $meta_key);
            $this->collect_acf_value_fragments($value, array($meta_key), $field, $fragments, array('kind' => 'acf_legacy_meta'));
        }
        $source_fragments = array();
        foreach ($fragments as $id => $fragment) {
            $source_fragments[$id] = $fragment['content'];
        }
        $translations = $source_fragments ? $this->translate_gutenberg_fragment_map($source_fragments, $source_language, $language) : array();
        foreach ($translations as $id => $value) {
            if (isset($fragments[$id])) {
                $this->set_nested_array_value($legacy, $fragments[$id]['value_path'], $value);
            }
        }
        $translated['__linguarank_ai_acf_meta'] = $legacy;

        return $translated;
    }

    private function translate_custom_meta_value($value, $source_language, $language, $context) {
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || !$this->has_translatable_text($trimmed)) {
                return $value;
            }

            return $this->translate_plain_text($value, $source_language, $language, $context);
        }

        if (is_array($value)) {
            $translated = array();
            foreach ($value as $key => $item) {
                $translated[$key] = $this->translate_custom_meta_value($item, $source_language, $language, $context . '.' . (string) $key);
            }

            return $translated;
        }

        return $value;
    }

    private function localize_reusable_block_refs($content, $source_language, $language) {
        if ($this->option('translate_reusable_blocks') !== '1' || strpos((string) $content, '<!-- wp:block') === false) {
            return $content;
        }

        return preg_replace_callback('/<!--\s+wp:block\s+(\{.*?"ref"\s*:\s*(\d+).*?\})\s+\/-->/s', function ($match) use ($source_language, $language) {
            $translated_ref = $this->translate_reusable_block(absint($match[2]), $source_language, $language);
            if (!$translated_ref || $translated_ref === absint($match[2])) {
                return $match[0];
            }

            $attrs = json_decode($match[1], true);
            if (!is_array($attrs)) {
                return $match[0];
            }

            $attrs['ref'] = $translated_ref;

            return '<!-- wp:block ' . wp_json_encode($attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' /-->';
        }, (string) $content);
    }

    private function translate_reusable_block($block_id, $source_language, $language) {
        $block = get_post($block_id);
        if (!$block || $block->post_type !== 'wp_block') {
            return 0;
        }

        $translations = $this->polylang_post_translations($block_id);
        if (!empty($translations[$language])) {
            return absint($translations[$language]);
        }

        $translated_title = $this->translate_plain_text($block->post_title ?: 'Reusable block', $source_language, $language, 'reusable block title');
        $translated_content = $this->translate_gutenberg_content($block->post_content, $source_language, $language, $block_id);
        $post_data = array(
            'post_type' => 'wp_block',
            'post_status' => $block->post_status,
            'post_title' => $translated_title,
            'post_content' => $translated_content,
            'post_author' => $block->post_author,
        );

        $this->rendering_translation = true;
        $result = wp_insert_post(wp_slash($post_data), true);
        $this->rendering_translation = false;
        if (is_wp_error($result)) {
            throw new RuntimeException('Could not save translated reusable block: ' . esc_html($result->get_error_message()));
        }

        $translated_block_id = absint($result);
        if ($this->polylang_active()) {
            LinguaRank_AI_Language_Bridge::set_post_language($block_id, $source_language);
            LinguaRank_AI_Language_Bridge::set_post_language($translated_block_id, $language);
            $translations[$source_language] = absint($block_id);
            $translations[$language] = $translated_block_id;
            LinguaRank_AI_Language_Bridge::save_post_translations($translations);
        }

        return $translated_block_id;
    }

    private function localize_internal_links($content, $language) {
        if ($this->option('localize_internal_links') !== '1' || strpos((string) $content, 'href=') === false || !function_exists('url_to_postid')) {
            return $content;
        }

        return preg_replace_callback('/href=(["\'])(.*?)\1/i', function ($match) use ($language) {
            $url = html_entity_decode((string) $match[2], ENT_QUOTES, get_bloginfo('charset') ?: 'UTF-8');
            $post_id = url_to_postid($url);
            if (!$post_id || !$this->polylang_active()) {
                return $match[0];
            }

            $translated_id = LinguaRank_AI_Language_Bridge::translated_post($post_id, $language);
            if (!$translated_id || $translated_id === $post_id) {
                return $match[0];
            }

            $translated_url = get_permalink($translated_id);
            if (!$translated_url) {
                return $match[0];
            }

            return 'href=' . $match[1] . esc_url($translated_url) . $match[1];
        }, (string) $content);
    }

    private function upsert_polylang_translation($source_post, $source_language, $language, $title, $content, $excerpt, $seo, $hash, $custom_meta = array()) {
        if (!$this->polylang_active()) {
            return 0;
        }

        if (!in_array($language, $this->polylang_language_codes(), true)) {
            throw new RuntimeException('Polylang language is not configured: ' . esc_html((string) $language));
        }

        $translations = $this->polylang_post_translations($source_post->ID);
        $translation_post_id = !empty($translations[$language]) ? absint($translations[$language]) : 0;
        if ($translation_post_id === absint($source_post->ID)) {
            $translation_post_id = 0;
        }

        if (!$translation_post_id) {
            $stored = absint(get_post_meta($source_post->ID, $this->meta_key('post', $language), true));
            if ($stored && get_post($stored)) {
                $translation_post_id = $stored;
            }
        }

        $this->assert_translation_writable($translation_post_id);

        $existing_translation = $translation_post_id ? get_post($translation_post_id) : null;
        if ($existing_translation && $existing_translation->post_status === 'publish' && $existing_translation->post_name !== '') {
            $seo['url'] = $existing_translation->post_name;
        }

        $post_parent = 0;
        if (!empty($source_post->post_parent)) {
            $parent_translations = $this->polylang_post_translations($source_post->post_parent);
            $post_parent = !empty($parent_translations[$language]) ? absint($parent_translations[$language]) : 0;
        }

        $post_data = array(
            'post_type' => $source_post->post_type,
            'post_status' => $this->translated_post_status($source_post->post_status),
            'post_author' => $source_post->post_author,
            'post_parent' => $post_parent,
            'menu_order' => $source_post->menu_order,
            'comment_status' => $source_post->comment_status,
            'ping_status' => $source_post->ping_status,
            'post_password' => $source_post->post_password,
            'post_title' => $title,
            'post_content' => $content,
            'post_excerpt' => $excerpt,
            'post_name' => !empty($seo['url']) ? $seo['url'] : $this->sanitize_translated_slug($title, $language, $title),
        );

        $this->rendering_translation = true;
        if ($translation_post_id) {
            $this->save_translation_snapshot($source_post->ID, $translation_post_id, $language);
            $post_data['ID'] = $translation_post_id;
            $result = wp_update_post(wp_slash($post_data), true);
        } else {
            $result = wp_insert_post(wp_slash($post_data), true);
        }
        $this->rendering_translation = false;

        if (is_wp_error($result)) {
            throw new RuntimeException('Could not save Polylang translation: ' . esc_html($result->get_error_message()));
        }

        $translation_post_id = absint($result);
        $seo['url'] = (string) get_post_field('post_name', $translation_post_id);
        LinguaRank_AI_Language_Bridge::set_post_language($source_post->ID, $source_language);
        LinguaRank_AI_Language_Bridge::set_post_language($translation_post_id, $language);

        $translations = $this->polylang_post_translations($source_post->ID);
        $translations[$source_language] = absint($source_post->ID);
        $translations[$language] = $translation_post_id;
        LinguaRank_AI_Language_Bridge::save_post_translations($translations);

        update_post_meta($translation_post_id, '_linguarank_ai_source_post_id', absint($source_post->ID));
        update_post_meta($translation_post_id, '_linguarank_ai_source_language', $language);
        update_post_meta($translation_post_id, '_linguarank_ai_source_hash', $hash);
        update_post_meta($translation_post_id, '_linguarank_ai_translation_language', $language);

        $this->copy_translation_taxonomies($source_post, $translation_post_id, $language);
        $this->copy_translation_meta($source_post->ID, $translation_post_id, $seo, $custom_meta, $source_language, $language);
        LinguaRank_AI_Workflow::save_generated_fingerprint($translation_post_id, $this->source_hash(get_post($translation_post_id)));
        do_action('linguarank_ai_translation_saved', absint($source_post->ID), $translation_post_id, sanitize_key($source_language), sanitize_key($language));

        return $translation_post_id;
    }

    private function copy_translation_meta($source_post_id, $translation_post_id, $seo, $custom_meta = array(), $source_language = '', $language = '') {
        foreach (array('_thumbnail_id', '_wp_page_template') as $meta_key) {
            $value = get_post_meta($source_post_id, $meta_key, true);
            if ($value !== '') {
                update_post_meta($translation_post_id, $meta_key, wp_slash($value));
            }
        }

        foreach (array(
            '_yoast_wpseo_meta-robots-noindex',
            '_yoast_wpseo_meta-robots-nofollow',
            '_yoast_wpseo_meta-robots-adv',
            '_yoast_wpseo_is_cornerstone',
            '_yoast_wpseo_opengraph-image',
            '_yoast_wpseo_opengraph-image-id',
            '_yoast_wpseo_twitter-image',
            '_yoast_wpseo_twitter-image-id',
        ) as $meta_key) {
            $value = get_post_meta($source_post_id, $meta_key, true);
            if ($value !== '') {
                update_post_meta($translation_post_id, $meta_key, wp_slash($value));
            }
        }

        if (!empty($seo['title'])) {
            update_post_meta($translation_post_id, '_yoast_wpseo_title', $seo['title']);
            update_post_meta($translation_post_id, 'rank_math_title', $seo['title']);
            update_post_meta($translation_post_id, '_seopress_titles_title', $seo['title']);
            update_post_meta($translation_post_id, 'seopress_titles_title', $seo['title']);
            update_post_meta($translation_post_id, '_aioseo_title', $seo['title']);
            update_post_meta($translation_post_id, 'aioseo_title', $seo['title']);
            update_post_meta($translation_post_id, 'uas_seo_title', $seo['title']);
            update_post_meta($translation_post_id, '_uas_seo_title', $seo['title']);
        }
        if (!empty($seo['breadcrumb_title'])) {
            update_post_meta($translation_post_id, '_yoast_wpseo_bctitle', $seo['breadcrumb_title']);
        }
        if (!empty($seo['meta_description'])) {
            update_post_meta($translation_post_id, '_yoast_wpseo_metadesc', $seo['meta_description']);
            update_post_meta($translation_post_id, 'rank_math_description', $seo['meta_description']);
            update_post_meta($translation_post_id, '_seopress_titles_desc', $seo['meta_description']);
            update_post_meta($translation_post_id, 'seopress_titles_desc', $seo['meta_description']);
            update_post_meta($translation_post_id, '_aioseo_description', $seo['meta_description']);
            update_post_meta($translation_post_id, 'aioseo_description', $seo['meta_description']);
            update_post_meta($translation_post_id, 'uas_seo_description', $seo['meta_description']);
            update_post_meta($translation_post_id, '_uas_seo_description', $seo['meta_description']);
        }
        if (!empty($seo['focus_keyphrase'])) {
            update_post_meta($translation_post_id, '_yoast_wpseo_focuskw', $seo['focus_keyphrase']);
            update_post_meta($translation_post_id, 'rank_math_focus_keyword', $seo['focus_keyphrase']);
            update_post_meta($translation_post_id, '_seopress_analysis_target_kw', $seo['focus_keyphrase']);
            update_post_meta($translation_post_id, 'seopress_analysis_target_kw', $seo['focus_keyphrase']);
        }
        if (!empty($seo['meta_keywords'])) {
            $meta_keywords = is_array($seo['meta_keywords']) ? implode(', ', $seo['meta_keywords']) : (string) $seo['meta_keywords'];
            update_post_meta($translation_post_id, '_yoast_wpseo_metakeywords', $meta_keywords);
            update_post_meta($translation_post_id, '_aioseo_keywords', $meta_keywords);
            update_post_meta($translation_post_id, 'aioseo_keywords', $meta_keywords);
            update_post_meta($translation_post_id, 'uas_seo_keywords', $meta_keywords);
            update_post_meta($translation_post_id, '_uas_seo_keywords', $meta_keywords);
        } elseif (!empty($seo['focus_keyphrase'])) {
            update_post_meta($translation_post_id, '_yoast_wpseo_metakeywords', $seo['focus_keyphrase']);
            update_post_meta($translation_post_id, '_aioseo_keywords', $seo['focus_keyphrase']);
            update_post_meta($translation_post_id, 'aioseo_keywords', $seo['focus_keyphrase']);
            update_post_meta($translation_post_id, 'uas_seo_keywords', $seo['focus_keyphrase']);
            update_post_meta($translation_post_id, '_uas_seo_keywords', $seo['focus_keyphrase']);
        }
        if (!empty($seo['additional_keyphrases'])) {
            update_post_meta($translation_post_id, '_yoast_wpseo_focuskeywords', $this->yoast_json_keyphrases($seo['additional_keyphrases']));
        }
        if (!empty($seo['keyword_synonyms'])) {
            update_post_meta($translation_post_id, '_yoast_wpseo_keywordsynonyms', $this->yoast_json_keyphrases($seo['keyword_synonyms']));
        }
        if (!empty($seo['open_graph_title'])) {
            update_post_meta($translation_post_id, '_yoast_wpseo_opengraph-title', $seo['open_graph_title']);
        }
        if (!empty($seo['open_graph_description'])) {
            update_post_meta($translation_post_id, '_yoast_wpseo_opengraph-description', $seo['open_graph_description']);
        }
        if (!empty($seo['twitter_title'])) {
            update_post_meta($translation_post_id, '_yoast_wpseo_twitter-title', $seo['twitter_title']);
        }
        if (!empty($seo['twitter_description'])) {
            update_post_meta($translation_post_id, '_yoast_wpseo_twitter-description', $seo['twitter_description']);
        }
        if (!empty($seo['url'])) {
            update_post_meta($translation_post_id, 'uas_seo_slug', $seo['url']);
            update_post_meta($translation_post_id, '_uas_seo_slug', $seo['url']);
        }

        $elementor_documents = (array) ($custom_meta['__linguarank_ai_elementor_documents'] ?? array());
        $elementor_language = sanitize_key((string) ($custom_meta['__linguarank_ai_elementor_language'] ?? ''));
        if ($elementor_documents && $elementor_language && class_exists('LinguaRank_AI_Elementor')) {
            $elementor_result = LinguaRank_AI_Elementor::save_translation_documents(
                absint($source_post_id),
                absint($translation_post_id),
                $elementor_language,
                $elementor_documents
            );
            $this->record_log('info', sprintf(
                'Elementor saved: %d documents and %d referenced templates.',
                absint($elementor_result['documents'] ?? 0),
                absint($elementor_result['templates'] ?? 0)
            ), absint($source_post_id), $elementor_language);
        }

        $manual_meta = (array) ($custom_meta['__linguarank_ai_manual_meta'] ?? $custom_meta);
        foreach ($manual_meta as $meta_key => $value) {
            if (strpos((string) $meta_key, '__linguarank_ai_') === 0) {
                continue;
            }
            $meta_key = sanitize_key($meta_key) === $meta_key ? $meta_key : preg_replace('/[^A-Za-z0-9_\-:]/', '', (string) $meta_key);
            if ($meta_key === '' || strpos($meta_key, '_linguarank_ai_') === 0) {
                continue;
            }

            update_post_meta($translation_post_id, $meta_key, $value);
        }

        foreach ((array) ($custom_meta['__linguarank_ai_acf_fields'] ?? array()) as $selector => $field_data) {
            if (!is_array($field_data) || !array_key_exists('value', $field_data)) {
                continue;
            }
            $selector = sanitize_key((string) $selector);
            $field_name = sanitize_key((string) ($field_data['name'] ?? ''));
            if ($selector === '') {
                continue;
            }

            if (function_exists('update_field')) {
                update_field($selector, $field_data['value'], $translation_post_id);
            } elseif ($field_name !== '') {
                update_post_meta($translation_post_id, $field_name, $field_data['value']);
                if (strpos($selector, 'field_') === 0) {
                    update_post_meta($translation_post_id, '_' . $field_name, $selector);
                }
            }
        }

        foreach ((array) ($custom_meta['__linguarank_ai_acf_meta'] ?? array()) as $meta_key => $value) {
            $meta_key = preg_replace('/[^A-Za-z0-9_\-:]/', '', (string) $meta_key);
            if ($meta_key === '' || strpos($meta_key, '_linguarank_ai_') === 0) {
                continue;
            }
            update_post_meta($translation_post_id, $meta_key, $value);
        }

        $this->copy_woocommerce_meta($source_post_id, $translation_post_id, $source_language, $language);
    }

    private function copy_woocommerce_meta($source_post_id, $translation_post_id, $source_language = '', $language = '') {
        if ($this->option('translate_woocommerce_meta', '1') !== '1') {
            return;
        }
        $source_post = get_post(absint($source_post_id));
        if (!$source_post || $source_post->post_type !== 'product') {
            return;
        }
        LinguaRank_AI_WooCommerce::sync(
            $source_post_id,
            $translation_post_id,
            $source_language,
            $language,
            $this->option('translate_woocommerce_variations', '1') === '1' ? function ($text, $from, $to, $context) {
                return $this->translate_plain_text($text, $from, $to, $context);
            } : null
        );
    }

    private function copy_translation_taxonomies($source_post, $translation_post_id, $language) {
        $taxonomies = get_object_taxonomies($source_post->post_type);
        $source_language = $this->post_source_language($source_post);
        foreach ($taxonomies as $taxonomy) {
            if (in_array($taxonomy, array('language', 'post_translations'), true)) {
                continue;
            }

            $terms = wp_get_object_terms($source_post->ID, $taxonomy, array('fields' => 'ids'));
            if (!is_wp_error($terms)) {
                $target_terms = array();
                foreach (array_map('absint', $terms) as $term_id) {
                    $target_terms[] = $this->translated_term_id($term_id, $language, $source_language) ?: $term_id;
                }

                wp_set_object_terms($translation_post_id, array_values(array_unique($target_terms)), $taxonomy, false);
            }
        }
    }

    private function translated_term_id($term_id, $language, $source_language = '') {
        if (!$this->polylang_active()) {
            return 0;
        }

        $translations = LinguaRank_AI_Language_Bridge::term_translations($term_id);
        if (is_array($translations) && !empty($translations[$language])) {
            return absint($translations[$language]);
        }

        if ($this->option('translate_taxonomy_terms') !== '1') {
            return 0;
        }

        $term = get_term(absint($term_id));
        if (!$term || is_wp_error($term)) {
            return 0;
        }

        $source_language = $source_language ?: $this->normalize_language_code(LinguaRank_AI_Language_Bridge::term_language($term_id));
        $source_language = $source_language ?: 'uk';
        $name = $this->translate_plain_text($term->name, $source_language, $language, 'taxonomy term name');
        $description = $term->description ? $this->translate_plain_text($term->description, $source_language, $language, 'taxonomy term description') : '';
        $slug = $this->sanitize_translated_slug($name, $language, $term->slug);
        $created = wp_insert_term($name, $term->taxonomy, array(
            'description' => $description,
            'slug' => $slug,
            'parent' => !empty($term->parent) ? ($this->translated_term_id($term->parent, $language, $source_language) ?: 0) : 0,
        ));

        if (is_wp_error($created)) {
            if ($created->get_error_code() === 'term_exists') {
                return absint($created->get_error_data());
            }

            throw new RuntimeException('Could not save translated term: ' . esc_html($created->get_error_message()));
        }

        $new_term_id = absint($created['term_id'] ?? 0);
        if (!$new_term_id) {
            return 0;
        }

        LinguaRank_AI_Language_Bridge::set_term_language($term_id, $source_language);
        LinguaRank_AI_Language_Bridge::set_term_language($new_term_id, $language);
        $translations = is_array($translations) ? $translations : array();
        $translations[$source_language] = absint($term_id);
        $translations[$language] = $new_term_id;
        LinguaRank_AI_Language_Bridge::save_term_translations($translations);

        return $new_term_id;
    }

}
