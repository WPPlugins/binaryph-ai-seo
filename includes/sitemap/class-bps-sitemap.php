<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Standalone XML sitemap. Disables WP core sitemap when our setting is on.
 * Falls back to deferring if Yoast/RM/AIOSEO has its own.
 */
class BPS_Sitemap {
    public static function init() {
        if (get_option('bps_sitemap_enabled', '1') !== '1') return;

        // If primary adapter is third-party SEO plugin that handles sitemaps, skip.
        $primary = BPS_Adapter_Factory::primary();
        if (!($primary instanceof BPS_Native_Adapter) && method_exists($primary, 'handles_sitemap') && $primary->handles_sitemap()) {
            return;
        }

        // Native/Override + a third-party SEO plugin still active = duplicate-tag conflict. That
        // plugin owns its sitemap (AIOSEO even serves it at the same /sitemap.xml, which our
        // top-priority rewrite would otherwise shadow), so defer ours too — mirroring the
        // head-tag fail-safe instead of serving a competing/colliding sitemap.
        if (BPS_Adapter_Factory::has_third_party_conflict()) {
            return;
        }

        add_filter('wp_sitemaps_enabled', '__return_false');
        add_action('init', [__CLASS__, 'rewrite']);
        add_action('init', [__CLASS__, 'maybe_flush'], 99);
        add_action('template_redirect', [__CLASS__, 'maybe_serve']);
        add_filter('query_vars', function ($v) { $v[] = 'bps_sitemap'; $v[] = 'bps_sitemap_type'; $v[] = 'bps_sitemap_page'; return $v; });
    }

    public static function maybe_flush() {
        if (get_transient('bps_flush_rewrites')) {
            delete_transient('bps_flush_rewrites');
            flush_rewrite_rules(false);
        }
    }

    public static function rewrite() {
        add_rewrite_rule('^sitemap\.xml$', 'index.php?bps_sitemap=index', 'top');
        // Capture [a-z0-9_-]+ for the type so custom post types added via the
        // `bps_sitemap_post_types` filter (e.g. product_variation, my-cpt, event2) route
        // correctly — the old [a-z]+ left those advertised in the index but unroutable, so
        // they 404'd as HTML. The type is still validated against types() in maybe_serve().
        add_rewrite_rule('^sitemap-([a-z0-9_-]+)-(\d+)\.xml$', 'index.php?bps_sitemap=feed&bps_sitemap_type=$matches[1]&bps_sitemap_page=$matches[2]', 'top');
    }

    public static function maybe_serve() {
        $kind = get_query_var('bps_sitemap');
        if (!$kind) return;

        // Validate type BEFORE setting the XML Content-Type header, otherwise a bad
        // /sitemap-bogus-1.xml URL would land in render_feed()'s wp_die() path and
        // emit an HTML error body under an application/xml header.
        if ($kind === 'feed') {
            $type = get_query_var('bps_sitemap_type');
            if (!in_array($type, self::types(), true)) {
                status_header(404);
                nocache_headers();
                wp_die(esc_html__('Sitemap not found.', 'binaryph-ai-seo'), '', ['response' => 404]);
            }
        }

        nocache_headers();
        header('Content-Type: application/xml; charset=' . get_option('blog_charset'));

        if ($kind === 'index') self::render_index();
        else self::render_feed(get_query_var('bps_sitemap_type'), max(1, (int) get_query_var('bps_sitemap_page')));
        exit;
    }

    public static function types() {
        $types = ['post', 'page'];
        if (post_type_exists('product')) $types[] = 'product';
        return apply_filters('bps_sitemap_post_types', $types);
    }

    private static function render_index() {
        // Cached 1h (busted on publish/delete below): crawlers hit the index constantly
        // and the uncached build ran a double-meta_query WP_Query count plus a MAX()
        // aggregate per post type per hit.
        $cached = get_transient('bps_sitemap_index');
        if (is_string($cached) && $cached !== '') {
            echo $cached; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML built below from escaped parts.
            return;
        }
        $per_page = 1000;
        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $out .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach (self::types() as $type) {
            $count = self::count($type);
            $pages = max(1, (int) ceil($count / $per_page));
            for ($i = 1; $i <= $pages; $i++) {
                $url = home_url("/sitemap-{$type}-{$i}.xml");
                // <lastmod> only on page 1: feeds are ordered modified-DESC, so the most
                // recently modified post always lands on page 1. The old code stamped the
                // SAME site-wide max on every page, which told crawlers deep pages had
                // changed when they hadn't.
                $lastmod = ($i === 1) ? self::last_modified($type) : '';
                $out .= "<sitemap><loc>" . esc_url($url) . "</loc>" . ($lastmod ? "<lastmod>" . esc_html($lastmod) . "</lastmod>" : '') . "</sitemap>\n";
            }
        }
        $out .= '</sitemapindex>';
        set_transient('bps_sitemap_index', $out, HOUR_IN_SECONDS);
        echo $out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML built above from escaped parts.
    }

    private static function render_feed($type, $page) {
        if (!in_array($type, self::types(), true)) wp_die('Bad sitemap', '', ['response' => 404]);
        $per_page = 1000;
        // base_query_args() sets fields=ids for the count path; we need full post objects
        // here to read post_modified_gmt without an extra SELECT per row.
        $q = new WP_Query(array_merge(self::base_query_args($type), [
            'fields'         => 'all',
            'posts_per_page' => $per_page,
            'paged'          => $page,
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'no_found_rows'  => true,
        ]));
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($q->posts as $p) {
            $url = get_permalink($p);
            $lastmod = self::gmt_to_w3c($p->post_modified_gmt);
            echo "<url><loc>" . esc_url($url) . "</loc>" . ($lastmod ? "<lastmod>" . esc_html($lastmod) . "</lastmod>" : '') . "</url>\n";
        }
        echo '</urlset>';
    }

    /**
     * Format a MySQL GMT datetime as W3C/ISO-8601. mysql2date('c', $gmt) would
     * interpret the naive GMT string as site-local time and stamp it with the
     * site's UTC offset — every timestamp wrong by the offset on non-UTC sites.
     */
    private static function gmt_to_w3c($gmt) {
        $ts = $gmt ? strtotime($gmt . ' +0000') : false;
        return $ts ? gmdate('c', $ts) : '';
    }

    /**
     * Shared query for both `count()` and `render_feed()`. Filters out password-protected
     * posts and any post flagged noindex via the BinaryPH or Yoast meta. The COUNT used
     * to be a raw `SELECT COUNT(*)`; that produced an index page advertising more
     * paginated sitemaps than the feed actually has, dropping legitimate URLs past the
     * per-page boundary.
     */
    private static function base_query_args($type) {
        // For each noindex meta key, include posts that EITHER don't have it OR have it set
        // to anything but '1'. Using compare='!=' alone would silently exclude every post
        // without that meta — i.e. all fresh content.
        return [
            'post_type'      => $type,
            'post_status'    => 'publish',
            'has_password'   => false,        // skip password-protected posts
            'fields'         => 'ids',        // count path doesn't need full posts
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- noindex flag must filter sitemap output; no alternative without storing a denormalised mirror.
            'meta_query'     => [
                'relation' => 'AND',
                [
                    'relation' => 'OR',
                    ['key' => '_bps_noindex', 'compare' => 'NOT EXISTS'],
                    ['key' => '_bps_noindex', 'value' => '1', 'compare' => '!='],
                ],
                [
                    'relation' => 'OR',
                    ['key' => '_yoast_wpseo_meta-robots-noindex', 'compare' => 'NOT EXISTS'],
                    ['key' => '_yoast_wpseo_meta-robots-noindex', 'value' => '1', 'compare' => '!='],
                ],
            ],
        ];
    }

    private static function count($type) {
        $q = new WP_Query(array_merge(self::base_query_args($type), [
            'posts_per_page' => 1,
            'fields'         => 'ids',
        ]));
        return (int) $q->found_posts;
    }

    private static function last_modified($type) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- per-request aggregate; see count() above.
        $r = $wpdb->get_var($wpdb->prepare("SELECT MAX(post_modified_gmt) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'", $type));
        return $r ? self::gmt_to_w3c($r) : '';
    }

    public static function flush_rules() {
        self::rewrite();
        flush_rewrite_rules(false);
    }
}

add_action('update_option_bps_sitemap_enabled', ['BPS_Sitemap', 'flush_rules']);

// Publish/delete invalidates the cached index (autosaves/revisions must not thrash it).
add_action('save_post', function ($post_id) {
    if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) return;
    delete_transient('bps_sitemap_index');
});
add_action('deleted_post', function () {
    delete_transient('bps_sitemap_index');
});
