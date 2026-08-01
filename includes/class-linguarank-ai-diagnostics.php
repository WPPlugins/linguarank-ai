<?php
/**
 * Privacy-conscious support report generation.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class LinguaRank_AI_Diagnostics {
    public static function report($version, $options, $logs, $extra = array()) {
        global $wpdb;
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins = get_plugins();
        $dependencies = array();
        foreach (array('polylang/polylang.php', 'elementor/elementor.php', 'advanced-custom-fields/acf.php', 'woocommerce/woocommerce.php', 'wordpress-seo/wp-seo.php') as $file) {
            if (isset($plugins[$file])) {
                $dependencies[$file] = array('version' => (string) ($plugins[$file]['Version'] ?? ''), 'active' => is_plugin_active($file));
            }
        }
        $safe_options = array();
        foreach ((array) $options as $key => $value) {
            if (preg_match('/(?:key|secret|password|token)/i', (string) $key)) {
                $safe_options[$key] = empty($value) ? 'not-configured' : 'configured-redacted';
            } elseif (in_array($key, array('glossary', 'glossary_entries'), true)) {
                $safe_options[$key] = is_array($value) ? count($value) . ' entries' : strlen((string) $value) . ' bytes';
            } else {
                $safe_options[$key] = $value;
            }
        }
        $safe_logs = array();
        foreach (array_slice((array) $logs, 0, 20) as $log) {
            $safe_logs[] = array(
                'time' => absint($log['time'] ?? 0),
                'level' => sanitize_key((string) ($log['level'] ?? 'info')),
                'message' => self::redact((string) ($log['message'] ?? '')),
                'post_id' => absint($log['post_id'] ?? 0),
                'language' => sanitize_key((string) ($log['language'] ?? '')),
            );
        }

        return array(
            'generated_at' => gmdate('c'),
            'linguarank_ai' => $version,
            'wordpress' => get_bloginfo('version'),
            'php' => PHP_VERSION,
            'multisite' => is_multisite(),
            'memory_limit' => ini_get('memory_limit'),
            'max_execution_time' => ini_get('max_execution_time'),
            'db_prefix_length' => strlen((string) $wpdb->prefix),
            'dependencies' => $dependencies,
            'options' => $safe_options,
            'cron' => array(
                'translation' => (bool) wp_next_scheduled('linguarank_ai_translate_post_event'),
                'review' => (bool) wp_next_scheduled('linguarank_ai_review_batch_event'),
            ),
            'logs' => $safe_logs,
            'extra' => (array) $extra,
        );
    }

    private static function redact($message) {
        $message = preg_replace('/\b(?:sk|AIza|svn_)[A-Za-z0-9_\-]{12,}\b/', '[redacted]', $message);
        $message = preg_replace('/Bearer\s+[^\s]+/i', 'Bearer [redacted]', $message);

        return sanitize_text_field((string) $message);
    }
}
