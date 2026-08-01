<?php
/**
 * Cleanup when LinguaRank AI is uninstalled.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

foreach (array('administrator', 'editor') as $linguarank_ai_role_name) {
    $linguarank_ai_role = get_role($linguarank_ai_role_name);
    if ($linguarank_ai_role) {
        $linguarank_ai_role->remove_cap('linguarank_ai_translate_posts');
        $linguarank_ai_role->remove_cap('linguarank_ai_review_translations');
    }
}

remove_role('linguarank_translator');

foreach (array(
    'linguarank_ai_options',
    'linguarank_ai_translation_memory_index',
    'linguarank_ai_recent_log',
    'linguarank_ai_usage_stats',
    'linguarank_ai_api_diagnostics',
) as $linguarank_ai_option_name) {
    delete_option($linguarank_ai_option_name);
}

if ($wpdb) {
    $linguarank_ai_table = preg_replace('/[^A-Za-z0-9_]/', '', $wpdb->prefix . 'linguarank_ai_translation_memory');
    if ($linguarank_ai_table !== '') {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- Drops only this plugin's sanitized uninstall table.
        $wpdb->query('DROP TABLE IF EXISTS `' . $linguarank_ai_table . '`');
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup removes this plugin's private post meta.
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
            $wpdb->esc_like('_linguarank_ai_') . '%'
        )
    );

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup removes legacy private options.
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like('linguarank_ai_tm_') . '%'
        )
    );
}
