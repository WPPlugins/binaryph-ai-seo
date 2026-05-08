<?php
if (!defined('ABSPATH')) exit;

/**
 * Custom-table writer for bps_audit and bps_ai_calls. Table identifiers are
 * $wpdb->prefix + hard-coded suffix (safe-by-construction). No core caching
 * API covers these tables.
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter

class BPS_Audit_Logger {
    public static function init() {
        // No-op; static logger.
    }

    public static function log($post_id, $field, $old, $new, $source = 'manual') {
        if (get_option('bps_audit_log_enabled', '1') !== '1') return;
        global $wpdb;
        $table = $wpdb->prefix . 'bps_audit';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->insert($table, [
            'post_id'    => (int) $post_id,
            'field'      => substr((string) $field, 0, 64),
            'old_value'  => is_scalar($old) ? (string) $old : maybe_serialize($old),
            'new_value'  => is_scalar($new) ? (string) $new : maybe_serialize($new),
            'source'     => substr((string) $source, 0, 32),
            'user_id'    => get_current_user_id(),
            'created_at' => current_time('mysql'),
        ]);
    }

    public static function recent($limit = 50, $offset = 0, $field = '') {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_audit';
        $where = '1=1';
        $args = [];
        if ($field) {
            $where .= ' AND field = %s';
            $args[] = $field;
        }
        $args[] = (int) $limit;
        $args[] = (int) $offset;
        $sql = "SELECT * FROM $table WHERE $where ORDER BY created_at DESC LIMIT %d OFFSET %d";
        // phpcs:ignore
        return $wpdb->get_results($wpdb->prepare($sql, $args));
    }

    public static function count() {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_audit';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM $table");
    }

    /**
     * Keeps the most recent N rows, drops the rest. Bounded by `bps_audit_max_rows` filter.
     * Caps the per-call DELETE at one batch — a single multi-million-row DELETE on shared
     * hosting locks the table long enough to stall the cron handler. Subsequent cron ticks
     * chip away at the backlog; the table stops growing as soon as `count <= cap + batch`.
     */
    public static function prune() {
        $cap = (int) apply_filters('bps_audit_max_rows', 5000);
        if ($cap <= 0) return;
        $batch = (int) apply_filters('bps_audit_prune_batch', 1000);
        if ($batch <= 0) $batch = 1000;
        global $wpdb;
        $table = $wpdb->prefix . 'bps_audit';
        $count = self::count();
        if ($count <= $cap) return;
        $to_delete = min($batch, $count - $cap);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query($wpdb->prepare("DELETE FROM $table ORDER BY id ASC LIMIT %d", $to_delete));
    }

    public static function ai_call_prune() {
        $cap = (int) apply_filters('bps_ai_calls_max_rows', 10000);
        if ($cap <= 0) return;
        $batch = (int) apply_filters('bps_ai_calls_prune_batch', 1000);
        if ($batch <= 0) $batch = 1000;
        global $wpdb;
        $table = $wpdb->prefix . 'bps_ai_calls';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table");
        if ($count <= $cap) return;
        $to_delete = min($batch, $count - $cap);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query($wpdb->prepare("DELETE FROM $table ORDER BY id ASC LIMIT %d", $to_delete));
    }
}
