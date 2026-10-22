<?php
if (!defined('ABSPATH')) exit;

/**
 * Custom-table writer for bps_audit and bps_ai_calls. Table identifiers are
 * $wpdb->prefix + hard-coded suffix (safe-by-construction). No core caching
 * API covers these tables.
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter

class BPS_Audit_Logger {
    public static function init(): void {
        // No-op; static logger.
    }

    /**
     * @param string $field
     * @param mixed $new
     * @param mixed $old
     * @param mixed $post_id
     * @param string $source
     */
    public static function log($post_id, $field, $old, $new, $source = 'manual'): void {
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

    /**
     * Shared WHERE builder for recent()/count() so a filtered UI can never show a total
     * that disagrees with its rows. `$search` matches against the post title (subquery  - 
     * the audit table stores only post_id). Returns [where_sql, args].
     * @param mixed $field
     * @param mixed $search
     * @param mixed $source
     * @return array<mixed>
     */
    private static function where_clause($field = '', $source = '', $search = ''): array {
        global $wpdb;
        $where = '1=1';
        $args = [];
        if ($field !== '') {
            $where .= ' AND field = %s';
            $args[] = $field;
        }
        if ($source !== '') {
            // Sources may carry a ':dryrun' suffix (e.g. 'cron:dryrun') - filter by
            // prefix so picking "cron" shows both live and dry-run cron writes.
            $where .= ' AND (source = %s OR source LIKE %s)';
            $args[] = $source;
            $args[] = $wpdb->esc_like($source) . ':%';
        }
        if ($search !== '') {
            $where .= " AND post_id IN (SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s)";
            $args[] = '%' . $wpdb->esc_like($search) . '%';
        }
        return [$where, $args];
    }

    /**
     * @param string $field
     * @param int $limit
     * @param int $offset
     * @param string $search
     * @param string|null $source
     * @return mixed
     */
    public static function recent($limit = 50, $offset = 0, $field = '', $source = '', $search = '') {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_audit';
        list($where, $args) = self::where_clause($field, $source, $search);
        $args[] = (int) $limit;
        $args[] = (int) $offset;
        $sql = "SELECT * FROM $table WHERE $where ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d";
        // phpcs:ignore
        return $wpdb->get_results($wpdb->prepare($sql, $args));
    }

    /**
     * @param string $field
     * @param string $search
     * @param string|null $source
     */
    public static function count($field = '', $source = '', $search = ''): int {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_audit';
        list($where, $args) = self::where_clause($field, $source, $search);
        $sql = "SELECT COUNT(*) FROM %i WHERE $where";
        array_unshift($args, $table);
        // Reviewed (code check): $where comes from where_clause(), which emits only fixed SQL with %s placeholders; every value is in $args.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var($wpdb->prepare($sql, $args));
    }

    /**
     * User-initiated deletion: drop rows older than $days days (0 = everything).
     * Batched so a huge table can't lock up the request; bounded by a soft time budget.
     * bps_audit ONLY - bps_ai_calls rows must survive, the monthly budget gate SUMs the
     * current month's cost from that table.
     *
     * @return int rows deleted
     * @param int $days
     */
    public static function clear_older_than($days): int {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_audit';
        $days = max(0, (int) $days);
        $deadline = time() + 20;
        $deleted = 0;
        if ($days === 0) {
            do {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $n = (int) $wpdb->query("DELETE FROM $table LIMIT 10000");
                $deleted += $n;
            } while ($n > 0 && time() < $deadline);
            return $deleted;
        }
        $cutoff = gmdate('Y-m-d H:i:s', (int) current_time('timestamp') - $days * DAY_IN_SECONDS);
        do {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $n = (int) $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE created_at < %s LIMIT 10000", $cutoff));
            $deleted += $n;
        } while ($n > 0 && time() < $deadline);
        return $deleted;
    }

    /**
     * Keeps the most recent N rows, drops the rest. Cap comes from the
     * `bps_audit_max_rows` option (Settings → Advanced) with the pre-existing filter of
     * the same name still winning for code-level overrides.
     * Caps the per-call DELETE at one batch - a single multi-million-row DELETE on shared
     * hosting locks the table long enough to stall the cron handler. Subsequent cron ticks
     * chip away at the backlog; the table stops growing as soon as `count <= cap + batch`.
     */
    public static function prune(): void {
        $cap = (int) apply_filters('bps_audit_max_rows', (int) get_option('bps_audit_max_rows', 5000));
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

    public static function ai_call_prune(): void {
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
