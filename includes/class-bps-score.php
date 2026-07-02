<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Score {
    public static function init() {}

    /**
     * Compute a 0-100 SEO health score from deterministic, cheap signals.
     */
    public static function compute() {
        $components = self::components();
        $total_weight = 0; $earned = 0;
        foreach ($components as $c) {
            $total_weight += $c['weight'];
            $earned += $c['weight'] * ($c['ratio']);
        }
        if ($total_weight === 0) return 0;
        return (int) round(($earned / $total_weight) * 100);
    }

    public static function components() {
        $totals = self::content_totals();

        $kw_ratio   = self::ratio($totals['with_kw'], $totals['posts']);
        $desc_ratio = self::ratio($totals['with_desc'], $totals['posts']);
        $title_ratio = self::ratio($totals['with_title'], $totals['posts']);
        $alt_ratio  = self::ratio($totals['imgs_with_alt'], $totals['imgs']);
        $sitemap_ok = (get_option('bps_sitemap_enabled', '1') === '1') ? 1.0 : 0.0;
        $robots_ok  = trim((string) get_option('bps_robots_txt', '')) !== '' ? 1.0 : 0.0;
        $org_ok     = trim((string) get_option('bps_org_name', '')) !== '' ? 1.0 : 0.0;
        $err404_ratio = self::err404_health();
        $readability_ok = self::readability_ratio();

        return [
            'focus_kw'      => ['label' => __('Focus keywords on posts', 'binaryph-ai-seo'), 'weight' => 20, 'ratio' => $kw_ratio],
            'meta_desc'     => ['label' => __('Search snippets on posts', 'binaryph-ai-seo'), 'weight' => 20, 'ratio' => $desc_ratio],
            'seo_title'     => ['label' => __('SEO titles on posts', 'binaryph-ai-seo'), 'weight' => 10, 'ratio' => $title_ratio],
            'image_alt'     => ['label' => __('Alt text on images', 'binaryph-ai-seo'), 'weight' => 15, 'ratio' => $alt_ratio],
            'sitemap'       => ['label' => __('Sitemap published', 'binaryph-ai-seo'), 'weight' => 10, 'ratio' => $sitemap_ok],
            'robots'        => ['label' => __('robots.txt configured', 'binaryph-ai-seo'), 'weight' => 5, 'ratio' => $robots_ok],
            'org_schema'    => ['label' => __('Organization info set', 'binaryph-ai-seo'), 'weight' => 5, 'ratio' => $org_ok],
            'err404'        => ['label' => __('Low 404 rate', 'binaryph-ai-seo'), 'weight' => 10, 'ratio' => $err404_ratio],
            'readability'   => ['label' => __('Readable content', 'binaryph-ai-seo'), 'weight' => 5, 'ratio' => $readability_ok],
        ];
    }

    private static function ratio($n, $total) {
        if ($total <= 0) return 1.0; // Empty = perfect (no work to do).
        return min(1.0, max(0.0, $n / $total));
    }

    public static function content_totals() {
        $cached = get_transient('bps_content_totals');
        if ($cached !== false) return $cached;

        global $wpdb;
        $types = ['post', 'page'];
        if (class_exists('WooCommerce')) $types[] = 'product';
        // $in is built from a hard-coded $types whitelist via esc_sql; safe-by-construction.
        $in = "'" . implode("','", array_map('esc_sql', $types)) . "'";

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $posts = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status='publish' AND post_type IN ($in)");
        // phpcs:enable

        $kw_keys = bps_meta_key_aliases('focus_kw');
        $desc_keys = bps_meta_key_aliases('meta_desc');
        $title_keys = bps_meta_key_aliases('seo_title');

        $with_kw   = self::count_with_meta($kw_keys, $types);
        $with_desc = self::count_with_meta($desc_keys, $types);
        $with_title = self::count_with_meta($title_keys, $types);

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $imgs = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment' AND post_mime_type LIKE 'image/%'");
        $imgs_with_alt = (int) $wpdb->get_var("SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type='attachment' AND p.post_mime_type LIKE 'image/%' AND pm.meta_key='_wp_attachment_image_alt' AND pm.meta_value <> ''");
        // phpcs:enable

        $totals = compact('posts', 'with_kw', 'with_desc', 'with_title', 'imgs', 'imgs_with_alt');
        set_transient('bps_content_totals', $totals, 5 * MINUTE_IN_SECONDS);
        return $totals;
    }

    private static function count_with_meta($keys, $types) {
        global $wpdb;
        // Both $in_keys and $in_types are built from caller-controlled whitelists via esc_sql; safe-by-construction.
        $in_keys = "'" . implode("','", array_map('esc_sql', $keys)) . "'";
        $in_types = "'" . implode("','", array_map('esc_sql', $types)) . "'";
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $count = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID WHERE p.post_status='publish' AND p.post_type IN ($in_types) AND pm.meta_key IN ($in_keys) AND pm.meta_value <> ''"
        );
        // phpcs:enable
        return $count;
    }

    private static function err404_health() {
        // Cached: compute() runs on every dashboard load and optimize poll, and this is a
        // table scan on sites with bot traffic. 5 minutes matches the totals transient.
        $cached = get_transient('bps_err404_ratio');
        if ($cached !== false) return (float) $cached;

        global $wpdb;
        $table = $wpdb->prefix . 'bps_404s';
        $redirects = $wpdb->prefix . 'bps_redirects';
        // Count only *unresolved* 404s — entries the user has already redirected (exact-source
        // match in bps_redirects) shouldn't keep counting against the score for 30 days.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $count = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM $table l
             WHERE l.last_hit >= DATE_SUB(NOW(), INTERVAL 30 DAY)
               AND NOT EXISTS (SELECT 1 FROM $redirects r WHERE r.source = l.url)"
        );
        // phpcs:enable
        $ratio = 0.2;
        if ($count === 0) $ratio = 1.0;
        elseif ($count <= 5) $ratio = 0.9;
        elseif ($count <= 20) $ratio = 0.7;
        elseif ($count <= 50) $ratio = 0.5;
        set_transient('bps_err404_ratio', $ratio, 5 * MINUTE_IN_SECONDS);
        return $ratio;
    }

    /**
     * Real readability signal (was a hard-coded 1.0 placeholder): average Flesch reading
     * ease over the 20 most recent posts, mapped so Flesch >= 60 ("plain English") earns
     * full credit. Cached 6 hours; content edits bust it via bust_cache().
     */
    private static function readability_ratio() {
        $cached = get_transient('bps_readability_ratio');
        if ($cached !== false) return (float) $cached;

        $ratio = 1.0; // No posts = nothing to penalise.
        if (class_exists('BPS_AI_Helpers')) {
            $posts = get_posts([
                'post_type'      => 'post',
                'post_status'    => 'publish',
                'posts_per_page' => 20,
                'orderby'        => 'date',
                'order'          => 'DESC',
            ]);
            $scores = [];
            foreach ($posts as $p) {
                $text = wp_strip_all_tags(strip_shortcodes((string) $p->post_content));
                if (str_word_count($text) < 50) continue; // too short to score meaningfully
                $scores[] = BPS_AI_Helpers::flesch_score($text);
            }
            if (!empty($scores)) {
                $avg = array_sum($scores) / count($scores);
                $ratio = max(0.0, min(1.0, $avg / 60));
            }
        }
        set_transient('bps_readability_ratio', $ratio, 6 * HOUR_IN_SECONDS);
        return $ratio;
    }

    public static function bust_cache() {
        delete_transient('bps_content_totals');
        delete_transient('bps_readability_ratio');
    }

    /**
     * Hook handler for added/updated/deleted post-meta. Busts the totals cache only when the
     * meta key is one of the SEO fields that feeds the dashboard counters — focus_kw / meta_desc /
     * seo_title aliases plus image alt. Earlier versions only listened to save_post, so bulk
     * media alt-fill and optimizer runs (which use update_post_meta directly) left the dashboard
     * showing stale numbers until the 5-minute transient expired.
     */
    public static function maybe_bust_cache_for_meta($meta_id, $object_id, $meta_key) {
        if (in_array($meta_key, self::tracked_meta_keys(), true)) self::bust_cache();
    }

    private static function tracked_meta_keys() {
        static $cached = null;
        if ($cached === null) {
            $keys = ['_wp_attachment_image_alt'];
            if (function_exists('bps_meta_key_aliases')) {
                foreach (['focus_kw', 'meta_desc', 'seo_title'] as $f) {
                    $keys = array_merge($keys, bps_meta_key_aliases($f));
                }
            }
            $cached = array_values(array_unique($keys));
        }
        return $cached;
    }
}

add_action('save_post',          ['BPS_Score', 'bust_cache']);
add_action('deleted_post',       ['BPS_Score', 'bust_cache']);
add_action('added_post_meta',    ['BPS_Score', 'maybe_bust_cache_for_meta'], 10, 3);
add_action('updated_post_meta',  ['BPS_Score', 'maybe_bust_cache_for_meta'], 10, 3);
add_action('deleted_post_meta',  ['BPS_Score', 'maybe_bust_cache_for_meta'], 10, 3);
