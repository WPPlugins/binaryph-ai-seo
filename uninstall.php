<?php
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

/**
 * Plugin uninstall: drops our custom tables and removes options/usermeta/postmeta.
 * Direct $wpdb->query is intentional — there is no core caching API for arbitrary
 * cleanup queries, and DROP TABLE / wide-LIKE deletes are inherently uncached.
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter

global $wpdb;

if (!function_exists('bps_uninstall_site')) {
    function bps_uninstall_site() {
        global $wpdb;

        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'bps\\_%' OR option_name LIKE 'binaryph\\_ai\\_seo\\_%' OR option_name LIKE '_transient_bps\\_%' OR option_name LIKE '_transient_timeout_bps\\_%'");

        foreach (['bps_audit', 'bps_redirects', 'bps_404s', 'bps_ai_calls'] as $t) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
            $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}{$t}");
        }

        foreach (['binaryph_ai_seo_cron_hook', 'bps_digest_hook', 'bps_link_scan_hook', 'bps_optimize_first_run', 'bps_optimize_catchup', 'bps_maintenance_hook'] as $hook) {
            $ts = wp_next_scheduled($hook);
            while ($ts) {
                wp_unschedule_event($ts, $hook);
                $ts = wp_next_scheduled($hook);
            }
            wp_clear_scheduled_hook($hook);
        }

        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE 'bps\\_%'");

        if (function_exists('wp_roles')) {
            foreach (wp_roles()->roles as $role_name => $_) {
                $role = get_role($role_name);
                if ($role) $role->remove_cap('bps_manage_seo');
            }
        }

        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_bps\\_%'");

        // Term-level SEO fields (focus kw, meta desc, canonical, noindex) are
        // stored in termmeta by BPS_Term_SEO and the migrator.
        $wpdb->query("DELETE FROM {$wpdb->termmeta} WHERE meta_key LIKE '\\_bps\\_%'");

        // The raw DELETEs above bypass the object cache — on Redis/Memcached sites the
        // deleted options/meta would keep being served from cache until natural expiry.
        wp_cache_flush();
    }
}

if (is_multisite()) {
    $sites = get_sites(['number' => 0, 'fields' => 'ids']);
    foreach ($sites as $blog_id) {
        switch_to_blog($blog_id);
        bps_uninstall_site();
        restore_current_blog();
    }
} else {
    bps_uninstall_site();
}
