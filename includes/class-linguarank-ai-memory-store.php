<?php
/**
 * Database-backed translation memory store.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class LinguaRank_AI_Memory_Store {
    private static $table_exists = array();

    private static function table_name($table) {
        return preg_replace('/[^A-Za-z0-9_]/', '', (string) $table);
    }

    public static function install($table) {
        $table = self::table_name($table);
        if ($table === '') {
            return;
        }
        global $wpdb;
        if (!$wpdb) {
            return;
        }

        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            memory_key varchar(96) NOT NULL,
            value longtext NOT NULL,
            type varchar(120) NOT NULL DEFAULT '',
            source_language varchar(24) NOT NULL DEFAULT '',
            target_language varchar(24) NOT NULL DEFAULT '',
            provider_signature varchar(191) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            last_used_at datetime NULL,
            hits bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (memory_key),
            KEY type_target (type, target_language),
            KEY created_at (created_at)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
        unset(self::$table_exists[$table]);
    }

    public static function exists($table) {
        $table = self::table_name($table);
        if ($table === '') {
            return false;
        }
        global $wpdb;
        if (!$wpdb) {
            return false;
        }
        if (array_key_exists($table, self::$table_exists)) {
            return self::$table_exists[$table];
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Checks for the plugin-owned translation memory table.
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));

        self::$table_exists[$table] = $found === $table;
        return self::$table_exists[$table];
    }

    public static function get($table, $key) {
        $table = self::table_name($table);
        global $wpdb;
        if (!self::exists($table)) {
            return '';
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name is sanitized and cannot be passed as a placeholder.
        $row = $wpdb->get_row($wpdb->prepare("SELECT value FROM {$table} WHERE memory_key = %s", sanitize_key($key)), ARRAY_A);
        if (!$row || !isset($row['value'])) {
            return '';
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name is sanitized and cannot be passed as a placeholder.
        $wpdb->query($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name is sanitized and cannot be passed as a placeholder.
            "UPDATE {$table} SET hits = hits + 1, last_used_at = %s WHERE memory_key = %s",
            current_time('mysql'),
            sanitize_key($key)
        ));

        return (string) $row['value'];
    }

    public static function set($table, $key, $payload) {
        $table = self::table_name($table);
        global $wpdb;
        if (!self::exists($table)) {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Translation memory is stored in the plugin-owned table.
        $result = $wpdb->replace($table, array(
            'memory_key' => sanitize_key($key),
            'value' => (string) ($payload['value'] ?? ''),
            'type' => sanitize_text_field((string) ($payload['type'] ?? '')),
            'source_language' => sanitize_key((string) ($payload['source_language'] ?? '')),
            'target_language' => sanitize_key((string) ($payload['target_language'] ?? '')),
            'provider_signature' => sanitize_text_field((string) ($payload['provider_signature'] ?? '')),
            'created_at' => current_time('mysql'),
            'last_used_at' => current_time('mysql'),
            'hits' => 0,
        ), array('%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d'));

        return $result !== false;
    }

    public static function count($table) {
        $table = self::table_name($table);
        global $wpdb;
        if (!self::exists($table)) {
            return 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name is sanitized and cannot be passed as a placeholder.
        return absint($wpdb->get_var("SELECT COUNT(*) FROM {$table}"));
    }

    public static function clear($table) {
        global $wpdb;
        $table = self::table_name($table);
        if (self::exists($table)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Clears the plugin-owned memory table on explicit admin action.
            $wpdb->query("TRUNCATE TABLE {$table}");
        }
    }

    public static function cleanup($table, $limit = 5000) {
        $table = self::table_name($table);
        global $wpdb;
        if (!self::exists($table)) {
            return;
        }

        $limit = max(1, absint($limit));
        $count = self::count($table);
        if ($count <= $limit) {
            return;
        }

        $delete_count = max(0, $count - $limit);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name is sanitized and cannot be passed as a placeholder.
        $wpdb->query($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name is sanitized and cannot be passed as a placeholder.
            "DELETE FROM {$table} ORDER BY COALESCE(last_used_at, created_at) ASC LIMIT %d",
            $delete_count
        ));
    }
}
