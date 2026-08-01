<?php
/**
 * Safe Elementor document translation support.
 *
 * Elementor stores editor content as JSON in post meta. This adapter extracts
 * only reader-facing values and writes translations back to their exact paths,
 * leaving layout, responsive settings, links, media and element IDs untouched.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class LinguaRank_AI_Elementor {
    const DATA_META_KEY = '_elementor_data';
    const MAX_TEMPLATE_DEPTH = 8;
    const MAX_TEMPLATE_DOCUMENTS = 50;

    private static $controls_cache = array();
    private static $fingerprint_cache = array();
    private static $adapters = array();

    /**
     * Register a reader-text adapter for a third-party Elementor widget.
     *
     * The callback receives settings and context and returns rows containing a
     * relative `path`, `content`, and optional `key`.
     */
    public static function register_adapter($widget_type, $callback) {
        $widget_type = sanitize_key((string) $widget_type);
        if ($widget_type === '' || !is_callable($callback)) {
            return false;
        }
        self::$adapters[$widget_type] = $callback;

        return true;
    }

    public static function unregister_adapter($widget_type) {
        $widget_type = sanitize_key((string) $widget_type);
        if (!isset(self::$adapters[$widget_type])) {
            return false;
        }
        unset(self::$adapters[$widget_type]);

        return true;
    }

    public static function post_has_data($post_id) {
        $raw = get_post_meta(absint($post_id), self::DATA_META_KEY, true);

        return is_array($raw) ? !empty($raw) : trim((string) $raw) !== '';
    }

    public static function decode($raw) {
        if (is_array($raw)) {
            return $raw;
        }

        $raw = trim((string) $raw);
        if ($raw === '') {
            return array();
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) && function_exists('wp_unslash')) {
            $decoded = json_decode(wp_unslash($raw), true);
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('Elementor data is not valid JSON.');
        }

        return $decoded;
    }

    public static function encode($data) {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $json = wp_json_encode($data, $flags);
        if (!is_string($json)) {
            throw new RuntimeException('Elementor data could not be encoded.');
        }

        return $json;
    }

    public static function collect_document_tree($post_id) {
        $documents = array();
        $visiting = array();
        self::collect_document(absint($post_id), $documents, $visiting, 0);

        return $documents;
    }

    private static function collect_document($post_id, &$documents, &$visiting, $depth) {
        if (!$post_id || isset($documents[$post_id]) || isset($visiting[$post_id])) {
            return;
        }
        if ($depth > self::MAX_TEMPLATE_DEPTH || count($documents) >= self::MAX_TEMPLATE_DOCUMENTS) {
            return;
        }

        $post = get_post($post_id);
        if (!$post) {
            return;
        }

        $raw = get_post_meta($post_id, self::DATA_META_KEY, true);
        if ((is_string($raw) && trim($raw) === '') || (is_array($raw) && !$raw)) {
            return;
        }

        $visiting[$post_id] = true;
        $data = self::decode($raw);
        $references = self::collect_template_references($data);
        $documents[$post_id] = array(
            'source_id' => $post_id,
            'post_type' => (string) $post->post_type,
            'post_title' => (string) $post->post_title,
            'post_status' => (string) $post->post_status,
            'post_author' => absint($post->post_author),
            'data' => $data,
            'fragments' => self::collect_fragments($data, $post_id),
            'references' => $references,
        );

        foreach ($references as $reference) {
            $template_id = absint($reference['source_id'] ?? 0);
            if ($template_id && get_post_type($template_id) === 'elementor_library') {
                self::collect_document($template_id, $documents, $visiting, $depth + 1);
            }
        }

        unset($visiting[$post_id]);
    }

    public static function fragment_map($documents) {
        $map = array();
        foreach ((array) $documents as $document) {
            foreach ((array) ($document['fragments'] ?? array()) as $id => $fragment) {
                $map[$id] = (string) ($fragment['content'] ?? '');
            }
        }

        return $map;
    }

    public static function apply_translation_map($documents, $translations) {
        foreach ($documents as $document_id => $document) {
            $data = (array) ($document['data'] ?? array());
            $fragments = (array) ($document['fragments'] ?? array());
            $before = self::protected_structure_hash($data, $fragments);

            foreach ($fragments as $id => $fragment) {
                if (!array_key_exists($id, $translations)) {
                    throw new RuntimeException('Elementor translation is missing a text fragment.');
                }
                $path = (array) ($fragment['path'] ?? array());
                $current = self::get_path_value($data, $path, $exists);
                if (!$exists || !is_string($current) || $current !== (string) ($fragment['content'] ?? '')) {
                    throw new RuntimeException('Elementor source data changed while translation was running.');
                }
                if (!self::set_path_value($data, $path, (string) $translations[$id])) {
                    throw new RuntimeException('Elementor translated text could not be written back.');
                }
            }

            $after = self::protected_structure_hash($data, $fragments);
            if (!hash_equals($before, $after)) {
                throw new RuntimeException('Elementor structure validation failed.');
            }

            self::decode(self::encode($data));
            $documents[$document_id]['translated_data'] = $data;
        }

        return $documents;
    }

    public static function save_translation_documents($source_post_id, $translation_post_id, $language, $documents) {
        $source_post_id = absint($source_post_id);
        $translation_post_id = absint($translation_post_id);
        $language = sanitize_key((string) $language);
        if (!$source_post_id || !$translation_post_id || !$language || empty($documents[$source_post_id])) {
            return array('documents' => 0, 'templates' => 0, 'fragments' => 0);
        }

        $id_map = array();
        $visiting = array();
        $templates = 0;
        foreach ($documents as $document_id => $document) {
            if (absint($document_id) === $source_post_id || (string) ($document['post_type'] ?? '') !== 'elementor_library') {
                continue;
            }
            self::ensure_template_translation(absint($document_id), $language, $documents, $id_map, $visiting, $templates);
        }

        $main = $documents[$source_post_id];
        $main_data = (array) ($main['translated_data'] ?? $main['data'] ?? array());
        $main_data = self::remap_template_references($main_data, (array) ($main['references'] ?? array()), $id_map);
        self::copy_document_meta($source_post_id, $translation_post_id);
        self::write_document_data($translation_post_id, $main_data);

        return array(
            'documents' => count($documents),
            'templates' => $templates,
            'fragments' => count(self::fragment_map($documents)),
        );
    }

    private static function ensure_template_translation($source_id, $language, $documents, &$id_map, &$visiting, &$templates) {
        if (isset($id_map[$source_id])) {
            return absint($id_map[$source_id]);
        }
        if (isset($visiting[$source_id]) || empty($documents[$source_id])) {
            return 0;
        }

        $visiting[$source_id] = true;
        $document = $documents[$source_id];
        foreach ((array) ($document['references'] ?? array()) as $reference) {
            $child_id = absint($reference['source_id'] ?? 0);
            if ($child_id && isset($documents[$child_id])) {
                self::ensure_template_translation($child_id, $language, $documents, $id_map, $visiting, $templates);
            }
        }

        $target_id = self::existing_template_translation($source_id, $language);
        $source = get_post($source_id);
        if (!$source) {
            unset($visiting[$source_id]);
            return 0;
        }

        $post_data = array(
            'post_type' => 'elementor_library',
            'post_status' => in_array($source->post_status, array('publish', 'draft', 'pending', 'private'), true) ? $source->post_status : 'draft',
            'post_author' => absint($source->post_author),
            'post_title' => (string) $source->post_title . ' (' . strtoupper($language) . ')',
            'post_content' => (string) $source->post_content,
            'post_excerpt' => (string) $source->post_excerpt,
        );
        if ($target_id) {
            $post_data['ID'] = $target_id;
            $result = wp_update_post(wp_slash($post_data), true);
        } else {
            $result = wp_insert_post(wp_slash($post_data), true);
        }
        if (is_wp_error($result)) {
            unset($visiting[$source_id]);
            throw new RuntimeException('Elementor saved template could not be copied: ' . esc_html($result->get_error_message()));
        }

        $target_id = absint($result);
        $id_map[$source_id] = $target_id;
        update_post_meta($source_id, '_linguarank_ai_elementor_template_' . $language, $target_id);
        update_post_meta($target_id, '_linguarank_ai_source_post_id', $source_id);
        update_post_meta($target_id, '_linguarank_ai_translation_language', $language);

        $data = (array) ($document['translated_data'] ?? $document['data'] ?? array());
        $data = self::remap_template_references($data, (array) ($document['references'] ?? array()), $id_map);
        self::copy_document_meta($source_id, $target_id);
        self::copy_template_taxonomies($source_id, $target_id);
        self::write_document_data($target_id, $data);
        self::link_template_in_polylang($source_id, $target_id, $language);

        $templates++;
        unset($visiting[$source_id]);

        return $target_id;
    }

    private static function existing_template_translation($source_id, $language) {
        if (function_exists('pll_is_translated_post_type') && pll_is_translated_post_type('elementor_library') && function_exists('pll_get_post')) {
            $translated = absint(pll_get_post($source_id, $language));
            if ($translated && get_post_type($translated) === 'elementor_library') {
                return $translated;
            }
        }

        $stored = absint(get_post_meta($source_id, '_linguarank_ai_elementor_template_' . $language, true));

        return $stored && get_post_type($stored) === 'elementor_library' ? $stored : 0;
    }

    private static function link_template_in_polylang($source_id, $target_id, $language) {
        if (!function_exists('pll_is_translated_post_type') || !pll_is_translated_post_type('elementor_library')) {
            return;
        }
        if (!function_exists('pll_get_post_language') || !function_exists('pll_set_post_language') || !function_exists('pll_save_post_translations')) {
            return;
        }

        $source_language = (string) pll_get_post_language($source_id, 'slug');
        if ($source_language === '') {
            return;
        }
        pll_set_post_language($target_id, $language);
        $translations = function_exists('pll_get_post_translations') ? (array) pll_get_post_translations($source_id) : array();
        $translations[$source_language] = $source_id;
        $translations[$language] = $target_id;
        pll_save_post_translations($translations);
    }

    private static function copy_template_taxonomies($source_id, $target_id) {
        foreach (array('elementor_library_type', 'elementor_library_category') as $taxonomy) {
            if (!taxonomy_exists($taxonomy)) {
                continue;
            }
            $term_ids = wp_get_object_terms($source_id, $taxonomy, array('fields' => 'ids'));
            if (!is_wp_error($term_ids)) {
                wp_set_object_terms($target_id, array_map('absint', $term_ids), $taxonomy, false);
            }
        }
    }

    private static function copy_document_meta($source_id, $target_id) {
        $keys = array(
            '_elementor_edit_mode',
            '_elementor_template_type',
            '_elementor_version',
            '_elementor_pro_version',
            '_elementor_page_settings',
            '_elementor_conditions',
            '_elementor_location',
            '_elementor_popup_display_settings',
        );
        foreach ($keys as $key) {
            $value = get_post_meta($source_id, $key, true);
            if ($value === '') {
                delete_post_meta($target_id, $key);
            } else {
                update_post_meta($target_id, $key, $value);
            }
        }
    }

    private static function write_document_data($post_id, $data) {
        $json = self::encode($data);
        update_metadata('post', absint($post_id), self::DATA_META_KEY, wp_slash($json));

        delete_post_meta($post_id, '_elementor_element_cache');
        delete_post_meta($post_id, '_elementor_css');
        if (class_exists('\\Elementor\\Core\\Files\\CSS\\Post')) {
            try {
                $css = new \Elementor\Core\Files\CSS\Post(absint($post_id));
                $css->delete();
            } catch (Throwable $throwable) {
                delete_post_meta($post_id, '_elementor_css');
            }
        }
        if (class_exists('\\Elementor\\Plugin')) {
            try {
                $plugin = \Elementor\Plugin::$instance;
                if ($plugin && isset($plugin->db) && method_exists($plugin->db, 'save_plain_text')) {
                    $plugin->db->save_plain_text(absint($post_id));
                }
            } catch (Throwable $throwable) {
                // The JSON is authoritative; Elementor can rebuild plain text lazily.
            }
        }

        clean_post_cache(absint($post_id));
        do_action('linguarank_ai/elementor_after_save', absint($post_id), $data);
    }

    public static function fingerprint($post_id) {
        $post_id = absint($post_id);
        if (isset(self::$fingerprint_cache[$post_id])) {
            return self::$fingerprint_cache[$post_id];
        }
        if (!self::post_has_data($post_id)) {
            return '';
        }
        try {
            $documents = self::collect_document_tree($post_id);
            $payload = array();
            foreach ($documents as $id => $document) {
                $payload[(string) $id] = array(
                    'data' => $document['data'] ?? array(),
                    'references' => $document['references'] ?? array(),
                );
            }

            self::$fingerprint_cache[$post_id] = hash('sha256', self::encode($payload));
        } catch (Exception $exception) {
            self::$fingerprint_cache[$post_id] = hash('sha256', (string) get_post_meta($post_id, self::DATA_META_KEY, true));
        }

        return self::$fingerprint_cache[$post_id];
    }

    public static function collect_fragments($data, $document_id = 0) {
        $fragments = array();
        self::walk_elements((array) $data, array(), $fragments, absint($document_id));

        return apply_filters('linguarank_ai/elementor/fragments', $fragments, $data, absint($document_id));
    }

    private static function walk_elements($elements, $base_path, &$fragments, $document_id) {
        foreach ((array) $elements as $index => $element) {
            if (!is_array($element)) {
                continue;
            }
            $element_path = array_merge($base_path, array($index));
            $widget_type = (string) ($element['widgetType'] ?? $element['elType'] ?? 'element');
            if (isset($element['settings']) && is_array($element['settings'])) {
                $settings_path = array_merge($element_path, array('settings'));
                if (self::is_atomic_element($element)) {
                    self::walk_atomic_settings($element['settings'], $settings_path, $fragments, $document_id, $widget_type);
                } else {
                    $controls = self::controls_for_widget($widget_type);
                    self::walk_classic_settings($element['settings'], $settings_path, $controls, $fragments, $document_id, $widget_type);
                }
                self::walk_registered_adapter($widget_type, $element['settings'], $settings_path, $fragments, $document_id, $element);
            }
            if (!empty($element['elements']) && is_array($element['elements'])) {
                self::walk_elements($element['elements'], array_merge($element_path, array('elements')), $fragments, $document_id);
            }
        }
    }

    private static function walk_registered_adapter($widget_type, $settings, $settings_path, &$fragments, $document_id, $element) {
        $widget_type = sanitize_key((string) $widget_type);
        $callback = self::$adapters[$widget_type] ?? null;
        $callback = apply_filters('linguarank_ai/elementor/adapter', $callback, $widget_type, $element);
        if (!is_callable($callback)) {
            return;
        }
        try {
            $rows = call_user_func($callback, (array) $settings, array(
                'widget_type' => $widget_type,
                'document_id' => absint($document_id),
                'element' => $element,
            ));
            foreach ((array) $rows as $row) {
                if (!is_array($row) || !isset($row['content'])) {
                    continue;
                }
                $content = (string) $row['content'];
                $key = sanitize_key((string) ($row['key'] ?? 'content'));
                $path = array_merge($settings_path, array_values((array) ($row['path'] ?? array())));
                if ($path && self::is_reader_text($key, $content)) {
                    self::add_fragment($fragments, $document_id, $path, $content, $widget_type, $key);
                }
            }
        } catch (Throwable $throwable) {
            do_action('linguarank_ai/elementor/adapter_error', $throwable, $widget_type, $document_id);
        }
    }

    private static function is_atomic_element($element) {
        $type = (string) ($element['elType'] ?? '');
        if (strpos($type, 'e-') === 0) {
            return true;
        }

        return self::contains_typed_value((array) ($element['settings'] ?? array()));
    }

    private static function contains_typed_value($value) {
        if (!is_array($value)) {
            return false;
        }
        if (isset($value['$$type'])) {
            return true;
        }
        foreach ($value as $child) {
            if (is_array($child) && isset($child['$$type'])) {
                return true;
            }
        }

        return false;
    }

    private static function walk_atomic_settings($settings, $path, &$fragments, $document_id, $widget_type) {
        foreach ($settings as $key => $value) {
            self::walk_atomic_value($value, array_merge($path, array($key)), (string) $key, $fragments, $document_id, $widget_type);
        }
    }

    private static function walk_atomic_value($value, $path, $semantic_key, &$fragments, $document_id, $widget_type) {
        if (!is_array($value)) {
            if (is_string($value) && self::is_text_key($semantic_key) && self::is_reader_text($semantic_key, $value)) {
                self::add_fragment($fragments, $document_id, $path, $value, $widget_type, $semantic_key);
            }
            return;
        }

        $type = strtolower((string) ($value['$$type'] ?? ''));
        if ($type === 'html-v3') {
            $inner = $value['value'] ?? array();
            if (is_array($inner)) {
                if (isset($inner['content']['$$type']) && ($inner['content']['$$type'] ?? '') === 'string' && is_string($inner['content']['value'] ?? null)) {
                    $content = $inner['content']['value'];
                    if (self::is_reader_text($semantic_key, $content)) {
                        self::add_fragment($fragments, $document_id, array_merge($path, array('value', 'content', 'value')), $content, $widget_type, $semantic_key);
                    }
                }
                if (!empty($inner['children']) && is_array($inner['children'])) {
                    self::walk_atomic_html_children($inner['children'], array_merge($path, array('value', 'children')), $semantic_key, $fragments, $document_id, $widget_type);
                }
            }
            return;
        }
        if ($type === 'string') {
            $content = $value['value'] ?? null;
            if (is_string($content) && self::is_text_key($semantic_key) && self::is_reader_text($semantic_key, $content)) {
                self::add_fragment($fragments, $document_id, array_merge($path, array('value')), $content, $widget_type, $semantic_key);
            }
            return;
        }
        if ($type !== '') {
            return;
        }

        foreach ($value as $key => $child) {
            self::walk_atomic_value($child, array_merge($path, array($key)), (string) $key, $fragments, $document_id, $widget_type);
        }
    }

    private static function walk_atomic_html_children($children, $path, $semantic_key, &$fragments, $document_id, $widget_type) {
        foreach ($children as $index => $child) {
            if (!is_array($child)) {
                continue;
            }
            $child_path = array_merge($path, array($index));
            if (isset($child['content']) && is_string($child['content']) && self::is_reader_text($semantic_key, $child['content'])) {
                self::add_fragment($fragments, $document_id, array_merge($child_path, array('content')), $child['content'], $widget_type, $semantic_key);
            }
            if (!empty($child['children']) && is_array($child['children'])) {
                self::walk_atomic_html_children($child['children'], array_merge($child_path, array('children')), $semantic_key, $fragments, $document_id, $widget_type);
            }
        }
    }

    private static function walk_classic_settings($settings, $path, $controls, &$fragments, $document_id, $widget_type) {
        $known_widget = !empty($controls);
        foreach ($settings as $key => $value) {
            $control = isset($controls[$key]) && is_array($controls[$key]) ? $controls[$key] : array();
            if ($control) {
                self::walk_control_value($value, array_merge($path, array($key)), (string) $key, $control, $fragments, $document_id, $widget_type);
                continue;
            }
            self::walk_fallback_value($value, array_merge($path, array($key)), (string) $key, $fragments, $document_id, $widget_type, $known_widget);
        }
    }

    private static function walk_control_value($value, $path, $key, $control, &$fragments, $document_id, $widget_type) {
        $type = strtolower((string) ($control['type'] ?? ''));
        if (in_array($type, array('text', 'textarea', 'wysiwyg'), true)) {
            if (is_string($value) && self::is_reader_text($key, $value)) {
                self::add_fragment($fragments, $document_id, $path, $value, $widget_type, $key);
            }
            return;
        }
        if ($type === 'code') {
            if (is_string($value) && self::is_safe_html_control($key, $value) && self::is_reader_text($key, $value)) {
                self::add_fragment($fragments, $document_id, $path, $value, $widget_type, $key);
            }
            return;
        }
        if ($type === 'repeater' && is_array($value)) {
            $fields = self::normalize_repeater_fields((array) ($control['fields'] ?? array()));
            foreach ($value as $row_index => $row) {
                if (!is_array($row)) {
                    continue;
                }
                foreach ($row as $field_key => $field_value) {
                    $field = isset($fields[$field_key]) ? $fields[$field_key] : array();
                    if ($field) {
                        self::walk_control_value($field_value, array_merge($path, array($row_index, $field_key)), (string) $field_key, $field, $fragments, $document_id, $widget_type);
                    } else {
                        self::walk_fallback_value($field_value, array_merge($path, array($row_index, $field_key)), (string) $field_key, $fragments, $document_id, $widget_type, true);
                    }
                }
            }
        }
    }

    private static function normalize_repeater_fields($fields) {
        $normalized = array();
        foreach ($fields as $field_key => $field) {
            if (!is_array($field)) {
                continue;
            }
            $name = (string) ($field['name'] ?? (is_string($field_key) ? $field_key : ''));
            if ($name !== '') {
                $normalized[$name] = $field;
            }
        }

        return $normalized;
    }

    private static function walk_fallback_value($value, $path, $key, &$fragments, $document_id, $widget_type, $strict) {
        if (is_string($value)) {
            if ((!$strict || self::is_text_key($key)) && self::is_reader_text($key, $value)) {
                self::add_fragment($fragments, $document_id, $path, $value, $widget_type, $key);
            }
            return;
        }
        if (!is_array($value) || self::is_technical_key($key)) {
            return;
        }
        foreach ($value as $child_key => $child) {
            if ((string) $child_key === '_id') {
                continue;
            }
            self::walk_fallback_value($child, array_merge($path, array($child_key)), (string) $child_key, $fragments, $document_id, $widget_type, $strict);
        }
    }

    private static function controls_for_widget($widget_type) {
        if (isset(self::$controls_cache[$widget_type])) {
            return self::$controls_cache[$widget_type];
        }
        self::$controls_cache[$widget_type] = array();
        if (!class_exists('\\Elementor\\Plugin')) {
            return array();
        }

        try {
            $plugin = \Elementor\Plugin::$instance;
            if (!$plugin || !isset($plugin->widgets_manager) || !method_exists($plugin->widgets_manager, 'get_widget_types')) {
                return array();
            }
            $widget = $plugin->widgets_manager->get_widget_types($widget_type);
            if ($widget && method_exists($widget, 'get_controls')) {
                self::$controls_cache[$widget_type] = (array) $widget->get_controls();
            }
        } catch (Throwable $throwable) {
            self::$controls_cache[$widget_type] = array();
        }

        return apply_filters('linguarank_ai/elementor/widget_controls', self::$controls_cache[$widget_type], $widget_type);
    }

    private static function add_fragment(&$fragments, $document_id, $path, $content, $widget_type, $key) {
        $seed = (string) $document_id . '|' . implode('/', array_map('strval', $path));
        $id = 'elementor_' . absint($document_id) . '_' . substr(hash('sha256', $seed), 0, 16);
        $fragments[$id] = array(
            'path' => array_values($path),
            'content' => (string) $content,
            'context' => 'Elementor ' . sanitize_key($widget_type) . ' control ' . sanitize_key($key),
        );
    }

    private static function is_safe_html_control($key, $value) {
        if (!preg_match('/(?:^|_)(?:html|markup|content|text)(?:_|$)/i', (string) $key)) {
            return false;
        }

        return !preg_match('/<\?(?:php|=)|<script\b|<style\b|\bfunction\s*\(/i', (string) $value);
    }

    private static function is_text_key($key) {
        $key = strtolower((string) $key);
        if ($key === '' || self::is_technical_key($key)) {
            return false;
        }

        return (bool) preg_match('/(?:^|_)(?:title|subtitle|headline|heading|subheading|paragraph|text|copy|content|description|desc|summary|excerpt|caption|alt|aria_label|label|question|answer|name|position|role|quote|testimonial|author|note|feature|body|lead|eyebrow|kicker|button|cta|placeholder|message|notice|tooltip|prefix|suffix|before|after|address|location|badge|ribbon|tab|accordion|item|value)(?:_|$)/', $key);
    }

    private static function is_technical_key($key) {
        $key = strtolower((string) $key);
        if ($key === '' || strpos($key, '__') === 0) {
            return (bool) apply_filters('linguarank_ai/elementor/is_technical_key', true, $key);
        }
        $reader = '(?:title|subtitle|headline|heading|subheading|paragraph|text|copy|content|description|desc|summary|excerpt|caption|alt|aria_label|label|question|answer|name|position|role|quote|testimonial|author|note|feature|body|lead|eyebrow|kicker|button|cta|placeholder|message|notice|tooltip|prefix|suffix|before|after|address|location|badge|ribbon|tab|accordion|item|value)';
        $technical = '(?:url|uri|href|src|email|phone|tel|link|target|rel|nofollow|id|ids|image|images|media|file|files|icon|icons|class|classes|css|selector|color|colour|background|font|typography|width|height|size|unit|margin|padding|border|radius|spacing|align|animation|effect|speed|delay|duration|breakpoint|responsive|desktop|tablet|mobile|query|taxonomy|category|tag|post|template|shortcode|html_tag|layout|style|skin|type|key|token|endpoint|provider|position|order|columns|rows|offset|index|opacity|display|direction|method|action|source|format)';
        if (preg_match('/(?:^|_)' . $technical . '(?:_|$)/', $key)) {
            // Addon settings such as image_caption or link_label still contain
            // reader-facing text; the final semantic token is authoritative.
            if (preg_match('/(?:^|_)' . $reader . '$/', $key)) {
                return (bool) apply_filters('linguarank_ai/elementor/is_technical_key', false, $key);
            }
            return (bool) apply_filters('linguarank_ai/elementor/is_technical_key', true, $key);
        }
        if (preg_match('/(?:^|_)' . $reader . '(?:_|$)/', $key)) {
            return (bool) apply_filters('linguarank_ai/elementor/is_technical_key', false, $key);
        }

        $technical = in_array($key, array('position', 'order', 'columns', 'rows', 'offset', 'index', 'opacity', 'display', 'direction', 'method', 'action', 'source', 'format'), true);

        return (bool) apply_filters('linguarank_ai/elementor/is_technical_key', $technical, $key);
    }

    private static function is_reader_text($key, $value) {
        $value = trim((string) $value);
        if ($value === '' || self::is_technical_key($key)) {
            return false;
        }
        $without_dynamic = preg_replace('/\{\{.*?\}\}|\[\[[^\]]+\]\]/s', '', $value);
        if (!preg_match('/\p{L}{2}/u', (string) $without_dynamic)) {
            return false;
        }
        if (preg_match('~^(?:https?:|mailto:|tel:|//|/|#)~i', $value) || is_email($value)) {
            return false;
        }
        if (preg_match('/^#[A-Fa-f0-9]{3,8}$/', $value)
            || preg_match('/^[A-Za-z0-9_-]+\.(?:avif|gif|jpe?g|png|svg|webp|pdf|docx?|xlsx?|zip)(?:\?.*)?$/i', $value)
            || preg_match('/^[A-Za-z0-9_-]{24,}$/', $value)
            || preg_match('/^\s*[\[{].*[\]}]\s*$/s', $value)) {
            return false;
        }
        if (preg_match('/^\s*(?:yes|no|none|default|auto|true|false|on|off|left|right|center|top|bottom|start|end|solid|dashed|cover|contain|show|hide|fade|slide|horizontal|vertical)\s*$/i', $value)) {
            return false;
        }
        if (preg_match('/^\s*\[[A-Za-z0-9_-]+(?:\s+[^\]]*)?\]\s*$/', $value)) {
            return false;
        }
        if (preg_match('/<\?(?:php|=)|<script\b|<style\b/i', $value)) {
            return false;
        }

        return (bool) apply_filters('linguarank_ai/elementor/is_reader_text', true, $key, $value);
    }

    public static function compatibility_report() {
        $report = array();
        if (!class_exists('\\Elementor\\Plugin')) {
            return $report;
        }
        try {
            $manager = \Elementor\Plugin::$instance->widgets_manager ?? null;
            $widgets = $manager && method_exists($manager, 'get_widget_types') ? (array) $manager->get_widget_types() : array();
            foreach ($widgets as $widget_type => $widget) {
                $controls = self::controls_for_widget($widget_type);
                $reader_controls = 0;
                $repeaters = 0;
                foreach ($controls as $key => $control) {
                    $type = strtolower((string) ($control['type'] ?? ''));
                    if (in_array($type, array('text', 'textarea', 'wysiwyg', 'code'), true) && !self::is_technical_key($key)) {
                        $reader_controls++;
                    }
                    if ($type === 'repeater') {
                        $repeaters++;
                        foreach (self::normalize_repeater_fields((array) ($control['fields'] ?? array())) as $field_key => $field) {
                            if (in_array(strtolower((string) ($field['type'] ?? '')), array('text', 'textarea', 'wysiwyg'), true) && !self::is_technical_key($field_key)) {
                                $reader_controls++;
                            }
                        }
                    }
                }
                $has_adapter = isset(self::$adapters[sanitize_key((string) $widget_type)]);
                $report[] = array(
                    'widget' => sanitize_key((string) $widget_type),
                    'label' => is_object($widget) && method_exists($widget, 'get_title') ? wp_strip_all_tags((string) $widget->get_title()) : (string) $widget_type,
                    'class' => is_object($widget) ? get_class($widget) : '',
                    'controls' => count($controls),
                    'reader_controls' => $reader_controls,
                    'repeaters' => $repeaters,
                    'adapter' => $has_adapter,
                    'status' => ($reader_controls || $has_adapter) ? 'supported' : 'no_text_controls',
                );
            }
        } catch (Throwable $throwable) {
            return array();
        }
        usort($report, static function ($left, $right) {
            return strcasecmp((string) $left['label'], (string) $right['label']);
        });

        return $report;
    }

    private static function collect_template_references($data) {
        $references = array();
        self::walk_template_references($data, array(), $references);

        return $references;
    }

    private static function walk_template_references($value, $path, &$references) {
        if (!is_array($value)) {
            return;
        }
        foreach ($value as $key => $child) {
            $child_path = array_merge($path, array($key));
            if (in_array((string) $key, array('template_id', 'templateID', 'global_widget_id', 'loop_item', 'loop_template'), true)) {
                $source_id = absint($child);
                if ($source_id && get_post_type($source_id) === 'elementor_library') {
                    $references[] = array('path' => $child_path, 'source_id' => $source_id, 'kind' => 'value');
                    continue;
                }
            }
            if ((string) $key === 'shortcode' && is_string($child) && preg_match('/\[(?:elementor-template|elementor_template)\b[^\]]*\bid=["\']?(\d+)/i', $child, $match)) {
                $source_id = absint($match[1]);
                if ($source_id && get_post_type($source_id) === 'elementor_library') {
                    $references[] = array('path' => $child_path, 'source_id' => $source_id, 'kind' => 'shortcode');
                }
            }
            if (is_array($child)) {
                self::walk_template_references($child, $child_path, $references);
            }
        }
    }

    private static function remap_template_references($data, $references, $id_map) {
        foreach ($references as $reference) {
            $source_id = absint($reference['source_id'] ?? 0);
            $target_id = absint($id_map[$source_id] ?? 0);
            if (!$source_id || !$target_id) {
                continue;
            }
            $path = (array) ($reference['path'] ?? array());
            if (($reference['kind'] ?? 'value') === 'shortcode') {
                $current = self::get_path_value($data, $path, $exists);
                if ($exists && is_string($current)) {
                    $current = preg_replace('/(\bid=["\']?)' . preg_quote((string) $source_id, '/') . '(["\']?)/i', '$1' . $target_id . '$2', $current, 1);
                    self::set_path_value($data, $path, $current);
                }
            } else {
                self::set_path_value($data, $path, $target_id);
            }
        }

        return $data;
    }

    private static function protected_structure_hash($data, $fragments) {
        foreach ($fragments as $fragment) {
            self::set_path_value($data, (array) ($fragment['path'] ?? array()), '__LINGUARANK_TRANSLATED_TEXT__');
        }

        return hash('sha256', self::encode($data));
    }

    private static function get_path_value($data, $path, &$exists) {
        $exists = false;
        $current = $data;
        foreach ($path as $key) {
            if (!is_array($current) || !array_key_exists($key, $current)) {
                return null;
            }
            $current = $current[$key];
        }
        $exists = true;

        return $current;
    }

    private static function set_path_value(&$data, $path, $value) {
        if (!is_array($data) || !$path) {
            return false;
        }
        $current =& $data;
        $last = count($path) - 1;
        foreach ($path as $index => $key) {
            if (!is_array($current) || !array_key_exists($key, $current)) {
                return false;
            }
            if ($index === $last) {
                $current[$key] = $value;
                return true;
            }
            $current =& $current[$key];
        }

        return false;
    }
}
