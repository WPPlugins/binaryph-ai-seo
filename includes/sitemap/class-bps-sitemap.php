<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Standalone XML sitemap. Disables WP core sitemap when our setting is on.
 * Falls back to deferring if Yoast/RM/AIOSEO has its own.
 *
 * URLs:
 *   /sitemap.xml                    index
 *   /sitemap-{post_type}-{n}.xml    posts of one post type (with featured-image entries)
 *   /sitemap-tax-{taxonomy}-{n}.xml term archives of one taxonomy
 *   /sitemap.xsl                    stylesheet so humans get a readable table in a browser
 */
class BPS_Sitemap {
    const PER_PAGE   = 1000;
    const TAX_PREFIX = 'tax-';

    /**
     * True once init() decided this plugin serves /sitemap.xml on this request.
     * @var bool
     */
    private static $serving = false;

    public static function init(): void {
        if (get_option('bps_sitemap_enabled', '1') !== '1') return;

        // If primary adapter is third-party SEO plugin that handles sitemaps, skip.
        $primary = BPS_Adapter_Factory::primary();
        if (!($primary instanceof BPS_Native_Adapter) && method_exists($primary, 'handles_sitemap') && $primary->handles_sitemap()) {
            return;
        }

        // Native/Override + a third-party SEO plugin still active = duplicate-tag conflict. That
        // plugin owns its sitemap (AIOSEO even serves it at the same /sitemap.xml, which our
        // top-priority rewrite would otherwise shadow), so defer ours too - mirroring the
        // head-tag fail-safe instead of serving a competing/colliding sitemap.
        if (BPS_Adapter_Factory::has_third_party_conflict()) {
            return;
        }

        self::$serving = true;
        add_filter('wp_sitemaps_enabled', '__return_false');
        add_action('init', [__CLASS__, 'rewrite']);
        // Priority 0 - BEFORE core's redirect_canonical (template_redirect @ 10). On sites whose
        // permalink structure ends in "/", redirect_canonical 301'd /sitemap.xml to
        // /sitemap.xml/ (and every child sitemap likewise). Google Search Console then showed
        // the index as "Success" with 0 discovered pages because the child sitemaps it lists
        // all answered with redirects.
        add_action('template_redirect', [__CLASS__, 'maybe_serve'], 0);
        add_filter('redirect_canonical', [__CLASS__, 'no_canonical_redirect']);
        add_filter('query_vars', function ($v) { $v[] = 'bps_sitemap'; $v[] = 'bps_sitemap_type'; $v[] = 'bps_sitemap_page'; return $v; });
    }

    /**
     * Whether this plugin is the sitemap provider on this site.
     * @return mixed
     */
    public static function serving() {
        return self::$serving;
    }

    /**
     * Public sitemap index URL for robots.txt / llms.txt / the admin UI: ours when we serve
     * it, core's wp-sitemap.xml when core's is active, '' when a third-party plugin owns it
     * (that plugin advertises its own sitemap in robots.txt).
     * @return string
     */
    public static function url() {
        if (self::$serving) return home_url('/sitemap.xml');
        $primary = BPS_Adapter_Factory::primary();
        if (!($primary instanceof BPS_Native_Adapter) || BPS_Adapter_Factory::has_third_party_conflict()) return '';
        if (function_exists('wp_sitemaps_get_server') && function_exists('get_sitemap_url')) {
            $core = get_sitemap_url('index');
            return $core ? $core : '';
        }
        return '';
    }

    /**
     * @param mixed $redirect_url
     * @return mixed
     */
    public static function no_canonical_redirect($redirect_url) {
        return get_query_var('bps_sitemap') ? false : $redirect_url;
    }

    public static function rewrite(): void {
        // Trailing slash tolerated: anyone who already submitted the redirected
        // /sitemap.xml/ form to Search Console keeps getting a 200.
        add_rewrite_rule('^sitemap\.xml/?$', 'index.php?bps_sitemap=index', 'top');
        add_rewrite_rule('^sitemap\.xsl$', 'index.php?bps_sitemap=xsl', 'top');
        // Capture [a-z0-9_-]+ for the type so custom post types added via the
        // `bps_sitemap_post_types` filter (e.g. product_variation, my-cpt, event2) route
        // correctly. The type is still validated against the allow-lists in maybe_serve().
        add_rewrite_rule('^sitemap-([a-z0-9_-]+)-(\d+)\.xml/?$', 'index.php?bps_sitemap=feed&bps_sitemap_type=$matches[1]&bps_sitemap_page=$matches[2]', 'top');
    }

    public static function maybe_serve(): void {
        $kind = get_query_var('bps_sitemap');
        if (!$kind) return;

        if ($kind === 'xsl') {
            self::send_headers('text/xsl');
            echo self::stylesheet(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static XSL document with escaped translated strings.
            exit;
        }

        $page = max(1, (int) get_query_var('bps_sitemap_page'));
        // Validate BEFORE setting the XML Content-Type header, otherwise a bad
        // /sitemap-bogus-1.xml URL would emit an HTML error body under an XML header.
        if ($kind === 'feed') {
            $type = (string) get_query_var('bps_sitemap_type');
            if (!self::valid_feed($type, $page)) {
                status_header(404);
                nocache_headers();
                wp_die(esc_html__('Sitemap not found.', 'binaryph-ai-seo'), '', ['response' => 404]);
            }
        }

        self::send_headers('application/xml');
        if ($kind === 'index') {
            self::render_index();
        } else {
            $type = (string) get_query_var('bps_sitemap_type');
            if (strpos($type, self::TAX_PREFIX) === 0) self::render_terms(substr($type, strlen(self::TAX_PREFIX)), $page);
            else self::render_feed($type, $page);
        }
        exit;
    }

    /**
     * @param string $content_type
     */
    private static function send_headers($content_type): void {
        status_header(200);
        nocache_headers();
        header('Content-Type: ' . $content_type . '; charset=' . get_option('blog_charset'));
        // Sitemaps themselves should never show up as search results.
        header('X-Robots-Tag: noindex, follow', true);
    }

    /**
     * @param int $page
     * @param string $type
     * @return bool
     */
    private static function valid_feed($type, $page) {
        if (strpos($type, self::TAX_PREFIX) === 0) {
            $tax = substr($type, strlen(self::TAX_PREFIX));
            if (!in_array($tax, self::taxonomies(), true)) return false;
            return $page <= max(1, (int) ceil(self::count_terms($tax) / self::per_page()));
        }
        if (!in_array($type, self::types(), true)) return false;
        return $page <= max(1, (int) ceil(self::count($type) / self::per_page()));
    }

    public static function per_page(): int {
        $n = (int) apply_filters('bps_sitemap_per_page', self::PER_PAGE);
        return min(50000, max(1, $n));
    }

    /**
     * @return array<mixed>
     */
    public static function types(): array {
        // Every public post type except attachments (attachment pages are thin and are
        // usually redirected to their parent - see bps_redirect_attachments).
        $types = array_values(array_diff(get_post_types(['public' => true], 'names'), ['attachment']));
        return array_values(array_unique(array_filter((array) apply_filters('bps_sitemap_post_types', $types), 'post_type_exists')));
    }

    /**
     * @return array<mixed>
     */
    public static function taxonomies(): array {
        $taxes = array_values(array_diff(get_taxonomies(['public' => true, 'rewrite' => true], 'names'), ['post_format']));
        // A taxonomy the owner keeps out of search (Settings → Links) has no place in a sitemap:
        // listing a noindex URL sends crawlers two opposite signals.
        $taxes = array_values(array_diff($taxes, BPS_Native_Output::noindex_taxonomies()));
        $taxes = array_filter((array) apply_filters('bps_sitemap_taxonomies', $taxes), function ($t) {
            // The URL scheme routes on [a-z0-9_-]; anything else could never be fetched.
            return taxonomy_exists($t) && preg_match('/^[a-z0-9_-]+$/', $t);
        });
        return array_values(array_unique($taxes));
    }

    private static function render_index(): void {
        // Cached 1h (busted on publish/delete/term edits below): crawlers hit the index
        // constantly and the uncached build runs a count + MAX() per post type per hit.
        $cached = get_transient('bps_sitemap_index');
        if (is_string($cached) && $cached !== '') {
            echo $cached; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML built below from escaped parts.
            return;
        }
        $per_page = self::per_page();
        $out = self::xml_head();
        $out .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach (self::types() as $type) {
            $count = self::count($type);
            // The page sitemap also carries the homepage when the front page is the post list.
            if ($count === 0 && !($type === 'page' && self::home_is_post_list())) continue;
            $pages = max(1, (int) ceil($count / $per_page));
            for ($i = 1; $i <= $pages; $i++) {
                // <lastmod> only on page 1: feeds are ordered modified-DESC, so the most
                // recently modified post always lands on page 1.
                $lastmod = ($i === 1) ? self::last_modified($type) : '';
                $out .= self::sitemap_entry(home_url("/sitemap-{$type}-{$i}.xml"), $lastmod);
            }
        }
        foreach (self::taxonomies() as $tax) {
            $count = self::count_terms($tax);
            if ($count === 0) continue;
            $pages = (int) ceil($count / $per_page);
            for ($i = 1; $i <= $pages; $i++) {
                $out .= self::sitemap_entry(home_url('/sitemap-' . self::TAX_PREFIX . "{$tax}-{$i}.xml"), '');
            }
        }
        $out .= '</sitemapindex>';
        set_transient('bps_sitemap_index', $out, HOUR_IN_SECONDS);
        echo $out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML built above from escaped parts.
    }

    /**
     * @param mixed $lastmod
     * @param string $url
     */
    private static function sitemap_entry($url, $lastmod): string {
        return '<sitemap><loc>' . esc_url($url) . '</loc>' . ($lastmod ? '<lastmod>' . esc_html($lastmod) . '</lastmod>' : '') . "</sitemap>\n";
    }

    private static function xml_head(): string {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<?xml-stylesheet type="text/xsl" href="' . esc_url(home_url('/sitemap.xsl')) . '"?>' . "\n";
    }

    private static function home_is_post_list(): bool {
        return get_option('show_on_front') !== 'page' || !(int) get_option('page_on_front');
    }

    /**
     * @param int $page
     * @param string $type
     */
    private static function render_feed($type, $page): void {
        $per_page = self::per_page();
        // base_query_args() sets fields=ids for the count path; we need full post objects
        // here to read post_modified_gmt without an extra SELECT per row.
        $q = new WP_Query(array_merge(self::base_query_args($type), [
            'fields'                 => 'all',
            'posts_per_page'         => $per_page,
            'paged'                  => $page,
            'orderby'                => 'modified',
            'order'                  => 'DESC',
            'no_found_rows'          => true,
            'update_post_term_cache' => false,
        ]));
        // One query for every featured image instead of one per row.
        update_post_thumbnail_cache($q);

        echo self::xml_head(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static prolog, URL escaped inside.
        echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

        if ($type === 'page' && $page === 1 && self::home_is_post_list()) {
            echo self::url_entry(home_url('/'), self::last_modified('post'), []); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
        }
        foreach ($q->posts as $p) {
            $images = [];
            $thumb_id = get_post_thumbnail_id($p);
            if ($thumb_id) {
                $src = wp_get_attachment_image_url($thumb_id, 'full');
                if ($src) $images[] = $src;
            }
            $images = (array) apply_filters('bps_sitemap_post_images', $images, $p);
            echo self::url_entry(get_permalink($p), self::gmt_to_w3c($p->post_modified_gmt), $images); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
        }
        echo '</urlset>';
    }

    /**
     * @param int $page
     * @param string $tax
     */
    private static function render_terms($tax, $page): void {
        $per_page = self::per_page();
        $terms = get_terms(array_merge(self::term_query_args($tax), [
            'number'  => $per_page,
            'offset'  => ($page - 1) * $per_page,
            'orderby' => 'term_id',
            'order'   => 'ASC',
        ]));
        echo self::xml_head(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static prolog, URL escaped inside.
        echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        if (!is_wp_error($terms)) {
            foreach ($terms as $term) {
                $link = get_term_link($term);
                if (is_wp_error($link)) continue;
                echo self::url_entry($link, '', []); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
            }
        }
        echo '</urlset>';
    }

    /**
     * @param array<mixed> $images
     * @param mixed $lastmod
     * @param string|bool $loc
     */
    private static function url_entry($loc, $lastmod, $images): string {
        $out = '<url><loc>' . esc_url($loc) . '</loc>';
        if ($lastmod) $out .= '<lastmod>' . esc_html($lastmod) . '</lastmod>';
        foreach (array_unique(array_filter($images)) as $img) {
            $out .= '<image:image><image:loc>' . esc_url($img) . '</image:loc></image:image>';
        }
        return $out . "</url>\n";
    }

    /**
     * Format a MySQL GMT datetime as W3C/ISO-8601. mysql2date('c', $gmt) would
     * interpret the naive GMT string as site-local time and stamp it with the
     * site's UTC offset - every timestamp wrong by the offset on non-UTC sites.
     * @param mixed $gmt
     */
    private static function gmt_to_w3c($gmt): string {
        if (!$gmt || $gmt === '0000-00-00 00:00:00') return '';
        $ts = strtotime($gmt . ' +0000');
        return $ts ? gmdate('c', $ts) : '';
    }

    /**
     * Shared query for both `count()` and `render_feed()`. Filters out password-protected
     * posts and any post flagged noindex via the BinaryPH or Yoast meta. Count and feed
     * must agree or the index advertises pages the feed doesn't have.
     * @param mixed $type
     * @return array<mixed>
     */
    private static function base_query_args($type): array {
        // For each noindex meta key, include posts that EITHER don't have it OR have it set
        // to anything but '1'. Using compare='!=' alone would silently exclude every post
        // without that meta - i.e. all fresh content.
        return [
            'post_type'           => $type,
            'post_status'         => 'publish',
            'has_password'        => false,        // skip password-protected posts
            'ignore_sticky_posts' => true,
            'fields'              => 'ids',        // count path doesn't need full posts
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- noindex flag must filter sitemap output; no alternative without storing a denormalised mirror.
            'meta_query'          => [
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

    /**
     * Non-empty terms not flagged noindex via the term SEO box.
     * @param mixed $tax
     * @return array<mixed>
     */
    private static function term_query_args($tax): array {
        return [
            'taxonomy'   => $tax,
            'hide_empty' => true,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- same noindex filter as posts; term tables are small.
            'meta_query' => [
                'relation' => 'OR',
                ['key' => '_bps_noindex', 'compare' => 'NOT EXISTS'],
                ['key' => '_bps_noindex', 'value' => '1', 'compare' => '!='],
            ],
        ];
    }

    /**
     * @param mixed $type
     */
    private static function count($type): int {
        $q = new WP_Query(array_merge(self::base_query_args($type), [
            'posts_per_page' => 1,
            'fields'         => 'ids',
        ]));
        return (int) $q->found_posts;
    }

    /**
     * @param mixed $tax
     */
    private static function count_terms($tax): int {
        $n = get_terms(array_merge(self::term_query_args($tax), ['fields' => 'count']));
        return is_wp_error($n) ? 0 : (int) $n;
    }

    /**
     * Newest modification among the URLs the feed actually lists: the same filters as the
     * feed (no password, not noindex), so an edit to an excluded post never moves the
     * index's lastmod. An honest lastmod is the only kind crawlers keep trusting.
     *
     * @param mixed $type
     */
    private static function last_modified($type): string {
        $ids = get_posts(array_merge(self::base_query_args($type), [
            'posts_per_page'         => 1,
            'orderby'                => 'modified',
            'order'                  => 'DESC',
            'no_found_rows'          => true,
            'update_post_term_cache' => false,
        ]));
        if (empty($ids)) return '';
        $post = get_post((int) $ids[0]);
        return $post ? self::gmt_to_w3c($post->post_modified_gmt) : '';
    }

    /** Minimal XSL so a sitemap opened in a browser is a readable table instead of raw XML. */
    private static function stylesheet(): string {
        $title = esc_html__('XML Sitemap', 'binaryph-ai-seo');
        $intro = esc_html__('This sitemap is generated by BinaryPH AI SEO for search engines and AI crawlers.', 'binaryph-ai-seo');
        $col_url = esc_html__('URL', 'binaryph-ai-seo');
        $col_mod = esc_html__('Last modified', 'binaryph-ai-seo');
        $col_img = esc_html__('Images', 'binaryph-ai-seo');
        return <<<XSL
<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform" xmlns:s="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1" exclude-result-prefixes="s image">
<xsl:output method="html" encoding="UTF-8" indent="yes"/>
<xsl:template match="/">
<html><head><meta name="robots" content="noindex,follow"/><meta name="viewport" content="width=device-width,initial-scale=1"/><title>{$title}</title>
<style>body{font:14px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;margin:24px;color:#1d2327;background:#fff}h1{font-size:20px;margin:0 0 4px}p{color:#50575e;margin:0 0 16px}table{border-collapse:collapse;width:100%}th,td{text-align:left;padding:6px 10px;border-bottom:1px solid #dcdcde;word-break:break-all}th{background:#f6f7f7}a{color:#2271b1}@media (prefers-color-scheme:dark){body{background:#1d2327;color:#f0f0f1}p{color:#c3c4c7}th{background:#2c3338}th,td{border-color:#3c434a}a{color:#72aee6}}</style></head>
<body><h1>{$title}</h1><p>{$intro}</p>
<xsl:choose>
<xsl:when test="s:sitemapindex">
<p><xsl:value-of select="count(s:sitemapindex/s:sitemap)"/> sitemaps</p>
<table><tr><th>{$col_url}</th><th>{$col_mod}</th></tr>
<xsl:for-each select="s:sitemapindex/s:sitemap"><tr><td><a href="{s:loc}"><xsl:value-of select="s:loc"/></a></td><td><xsl:value-of select="s:lastmod"/></td></tr></xsl:for-each>
</table></xsl:when>
<xsl:otherwise>
<p><xsl:value-of select="count(s:urlset/s:url)"/> URLs</p>
<table><tr><th>{$col_url}</th><th>{$col_img}</th><th>{$col_mod}</th></tr>
<xsl:for-each select="s:urlset/s:url"><tr><td><a href="{s:loc}"><xsl:value-of select="s:loc"/></a></td><td><xsl:value-of select="count(image:image)"/></td><td><xsl:value-of select="s:lastmod"/></td></tr></xsl:for-each>
</table></xsl:otherwise>
</xsl:choose>
</body></html>
</xsl:template>
</xsl:stylesheet>
XSL;
    }

    public static function flush_rules(): void {
        self::rewrite();
        flush_rewrite_rules(false);
    }

    public static function bust_cache(): void {
        delete_transient('bps_sitemap_index');
    }
}

add_action('update_option_bps_sitemap_enabled', ['BPS_Sitemap', 'flush_rules']);
// Hiding or showing a whole taxonomy changes which term sitemaps the index lists.
add_action('add_option_bps_noindex_taxonomies', ['BPS_Sitemap', 'bust_cache']);
add_action('update_option_bps_noindex_taxonomies', ['BPS_Sitemap', 'bust_cache']);

// Publish/delete invalidates the cached index (autosaves/revisions must not thrash it).
add_action('save_post', function ($post_id) {
    if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) return;
    BPS_Sitemap::bust_cache();
});
add_action('deleted_post', ['BPS_Sitemap', 'bust_cache']);
// Term sitemaps appear/disappear as terms gain posts or get noindexed.
add_action('created_term', ['BPS_Sitemap', 'bust_cache']);
add_action('edited_term', ['BPS_Sitemap', 'bust_cache']);
add_action('delete_term', ['BPS_Sitemap', 'bust_cache']);
