<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Outputs SEO head tags when our Native adapter is the source of truth.
 * Defers entirely if a third-party SEO plugin (Yoast/RM/AIOSEO) is the primary adapter.
 *
 * Robots directives go through core's wp_robots API (one merged <meta name="robots">)
 * instead of extra echoed tags - core already prints max-image-preview:large, and the
 * old echo produced two conflicting robots tags on every noindexed page.
 */
class BPS_Native_Output {
    public static function init(): void {
        add_action('wp_head', [__CLASS__, 'output'], 1);
        add_filter('document_title_parts', [__CLASS__, 'filter_title']);
        add_filter('pre_get_document_title', [__CLASS__, 'pre_title'], 9);
        add_filter('wp_robots', [__CLASS__, 'robots'], 20);
        add_filter('query_loop_block_query_vars', [__CLASS__, 'note_query_loop'], 10, 2);
        add_action('template_redirect', [__CLASS__, 'feed_noindex']);
    }

    /**
     * Feeds (the site feed, every post's comment feed, term feeds) are for feed readers, not
     * search results: without a robots signal they pile up as "Crawled - currently not indexed"
     * or duplicates. noindex keeps them out of the index; follow and feed readers are unaffected.
     */
    public static function feed_noindex(): void {
        if (!is_feed() || headers_sent() || !self::active()) return;
        if (!apply_filters('bps_noindex_feeds', true)) return;
        // Another plugin already set robots rules for this feed: leave its header alone.
        foreach (headers_list() as $h) {
            if (stripos($h, 'x-robots-tag:') === 0) return;
        }
        header('X-Robots-Tag: noindex, follow', false);
    }

    /** @var array<string, true> Page parameters of Query Loops that paginate their own query. */
    private static array $own_query_pages = [];

    /**
     * WordPress calls this filter only for a Query Loop that runs its own query (not one that
     * inherits the main query), so it tells us which ?query-N-page= parameters really change
     * the list. In block themes the whole template renders before wp_head, in time for the
     * canonical.
     *
     * @param array<mixed> $query
     * @param mixed $block
     * @return array<mixed>
     */
    public static function note_query_loop($query, $block) {
        $id = ($block instanceof WP_Block && isset($block->context['queryId'])) ? 'query-' . $block->context['queryId'] . '-page' : 'query-page';
        self::$own_query_pages[$id] = true;
        return $query;
    }

    /**
     * Classic themes render the post content after wp_head: read its Query Loop blocks instead.
     *
     * @param array<mixed> $blocks
     */
    private static function note_content_query_loops(array $blocks): void {
        foreach ($blocks as $b) {
            if (!is_array($b)) continue;
            if (($b['blockName'] ?? '') === 'core/query') {
                // No query attribute means the block default, which inherits; a stored query
                // object without "inherit" runs its own query (as core renders it).
                $q = $b['attrs']['query'] ?? null;
                $inherits = !is_array($q) || !empty($q['inherit']);
                if (!$inherits) {
                    $id = isset($b['attrs']['queryId']) ? 'query-' . (int) $b['attrs']['queryId'] . '-page' : 'query-page';
                    self::$own_query_pages[$id] = true;
                }
            }
            if (!empty($b['innerBlocks']) && is_array($b['innerBlocks'])) self::note_content_query_loops($b['innerBlocks']);
        }
    }

    /**
     * Keeps the page number of a Query Loop that paginates on its own: page 2 of that list
     * shows different posts, so it is its own page, not a copy of page 1. The parameter of a
     * loop that follows the main query changes nothing and stays out of the canonical.
     */
    public static function with_query_loop_page(string $url): string {
        if (is_singular()) {
            $post = get_queried_object();
            if ($post instanceof WP_Post && has_block('core/query', $post)) self::note_content_query_loops(parse_blocks($post->post_content));
        }
        foreach (array_keys(self::$own_query_pages) as $key) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination parameter.
            $n = isset($_GET[$key]) ? absint(wp_unslash($_GET[$key])) : 0;
            if ($n > 1) $url = add_query_arg($key, $n, $url);
        }
        return $url;
    }

    /**
     * True when the address being served is not the queried post's own address: a forum topic,
     * a member profile or any other screen that another plugin draws inside a host page (forum,
     * community and membership plugins route their own URLs to one WordPress page). The host
     * page's title, description, canonical and schema describe a different page there, and a
     * canonical to the host tells search engines that every such URL is a copy of it. On these
     * views we print nothing and leave the head to WordPress and the plugin that owns the screen.
     *
     * WordPress's own variations of a post's address still count as the post itself: page
     * numbers, comment pages, feeds and registered endpoints (/amp/, account tabs).
     */
    public static function is_virtual_view(): bool {
        if (!is_singular()) return false;
        $post = get_queried_object();
        if (!$post instanceof WP_Post) return false;
        return (bool) apply_filters('bps_is_virtual_view', self::request_leaves_permalink($post), $post);
    }

    /**
     * Compares the path WordPress matched against its rewrite rules with the post's permalink.
     * Only pretty permalinks can route a foreign path to a post; without a matched rule the
     * answer is always "own address".
     *
     * @param WP_Post $post
     */
    private static function request_leaves_permalink($post): bool {
        global $wp, $wp_rewrite;
        if (!$wp instanceof WP || !$wp_rewrite instanceof WP_Rewrite) return false;
        if (empty($wp->did_permalink) || !$wp_rewrite->using_permalinks()) return false;
        $request = trim(rawurldecode((string) $wp->request), '/');
        if ($request === '') return false;
        $permalink = get_permalink($post);
        if (!$permalink) return false;

        // The permalink both as a full path and relative to the home path: WordPress strips the
        // home path (and "index.php/") from the request, but a language or proxy layer can leave
        // its prefix in. Either form matching means the request is this post.
        $full = trim(rawurldecode((string) wp_parse_url($permalink, PHP_URL_PATH)), '/');
        $home = trim(rawurldecode((string) wp_parse_url(home_url('/'), PHP_URL_PATH)), '/');
        $rel  = $full;
        if ($home !== '') {
            if (strcasecmp($rel, $home) === 0) $rel = '';
            elseif (stripos($rel, $home . '/') === 0) $rel = substr($rel, strlen($home) + 1);
        }
        $index = (string) $wp_rewrite->index;
        if ($index !== '') {
            if ($rel === $index) $rel = '';
            elseif (strpos($rel, $index . '/') === 0) $rel = substr($rel, strlen($index) + 1);
        }

        foreach (array_unique([$rel, $full]) as $own) {
            if ($own === '') {
                // Static front page: only WordPress's own suffixes (/page/2/) are still the page.
                if (self::is_core_suffix($request)) return false;
                continue;
            }
            if (strcasecmp($request, $own) === 0) return false;
            if (stripos($request, $own . '/') === 0 && self::is_core_suffix(substr($request, strlen($own) + 1))) return false;
            // A prefix in front of the post's own path (a language folder): still this post.
            if (strlen($request) > strlen($own) && strcasecmp(substr($request, -strlen($own) - 1), '/' . $own) === 0) return false;
        }
        return true;
    }

    /**
     * What WordPress itself appends to a post's address: /2/, /page/2/, /comment-page-2/,
     * /feed/, /embed/, /trackback/ and any endpoint registered with add_rewrite_endpoint().
     */
    private static function is_core_suffix(string $extra): bool {
        global $wp_rewrite;
        $pag  = preg_quote((string) $wp_rewrite->pagination_base, '#');
        $cpag = preg_quote((string) $wp_rewrite->comments_pagination_base, '#');
        if (preg_match('#^(?:\d+|' . $pag . '/\d+|' . $cpag . '-\d+|feed(?:/[a-z0-9_-]+)?|embed|trackback)$#i', $extra)) return true;
        foreach ((array) $wp_rewrite->endpoints as $endpoint) {
            $name = isset($endpoint[1]) ? (string) $endpoint[1] : '';
            if ($name !== '' && ($extra === $name || strpos($extra, $name . '/') === 0)) return true;
        }
        return false;
    }

    /**
     * Taxonomies the owner keeps out of search (Settings → Links): their term archives are
     * noindex and left out of the sitemap.
     *
     * @return list<string>
     */
    public static function noindex_taxonomies(): array {
        $stored = get_option('bps_noindex_taxonomies', []);
        if (!is_array($stored)) return [];
        return array_values(array_unique(array_filter(array_map('sanitize_key', array_map('strval', $stored)))));
    }

    /**
     * @return bool
     */
    public static function active() {
        // Fail-safe: if the user picked Standalone but a third-party SEO plugin is
        // also active, both would emit canonical/OG/robots/description tags on the
        // same page. Suppress ours to keep the HTML valid; the admin notice
        // (BPS_Adapter_Factory::maybe_show_conflict_notice) tells them how to fix it.
        if (BPS_Adapter_Factory::has_third_party_conflict()) return false;
        $primary = BPS_Adapter_Factory::primary();
        return $primary instanceof BPS_Native_Adapter;
    }

    /* ------------------------------------------------------------------ robots */

    /**
     * Single source of robots directives. Archive toggles (Settings → Links & Archives)
     * apply in every mode, as before; per-post / per-term noindex and the snippet
     * directives only when we own the head.
     * @param array<string, bool|string> $robots
     * @return array<string, bool|string>
     */
    public static function robots($robots) {
        $noindex = self::archive_noindex();
        if (self::active()) {
            if (is_singular()) {
                $id = get_queried_object_id();
                if ($id && BPS_Adapter_Factory::primary()->get_noindex($id)) $noindex = true;
            } elseif (is_category() || is_tag() || is_tax()) {
                $term = get_queried_object();
                if ($term && !empty($term->term_id) && get_term_meta($term->term_id, '_bps_noindex', true) === '1') $noindex = true;
            }
        }
        if ($noindex) {
            $robots['noindex'] = true;
            // noindex,follow (not nofollow): de-index the page while still letting crawlers
            // follow its links. Never contradict a nofollow core already set (private site).
            if (empty($robots['nofollow'])) $robots['follow'] = true;
            unset($robots['max-snippet'], $robots['max-video-preview']);
        } elseif (self::active() && empty($robots['noindex'])) {
            // Allow full-length text snippets and large previews - what Google's AI
            // Overviews / featured snippets and Bing's answers draw from.
            $robots['max-snippet'] = '-1';
            $robots['max-image-preview'] = 'large';
            $robots['max-video-preview'] = '-1';
        }
        return $robots;
    }

    private static function archive_noindex(): bool {
        if (is_admin()) return false;
        if (is_author() && get_option('bps_noindex_author', '0') === '1') return true;
        if (is_date()   && get_option('bps_noindex_date',   '1') === '1') return true;
        if (is_search() && get_option('bps_noindex_search', '1') === '1') return true;
        if (is_paged()  && get_option('bps_noindex_paged',  '0') === '1') return true;
        if (is_category() || is_tag() || is_tax()) {
            $term = get_queried_object();
            if ($term instanceof WP_Term && in_array($term->taxonomy, self::noindex_taxonomies(), true)) return true;
        }
        return false;
    }

    /* ------------------------------------------------------------------ values */

    /**
     * SEO title for a post with imported template variables resolved ('' when unset).
     * @param mixed $post
     * @return string
     */
    public static function seo_title($post) {
        $post = get_post($post);
        if (!$post) return '';
        return self::expand_vars((string) BPS_Adapter_Factory::primary()->get_seo_title($post->ID), $post);
    }

    /**
     * Meta description for a post: stored snippet, else a trimmed excerpt.
     * @param bool $fallback
     * @param mixed $post
     * @return string
     */
    public static function meta_desc($post, $fallback = true) {
        $post = get_post($post);
        if (!$post) return '';
        $desc = self::expand_vars((string) BPS_Adapter_Factory::primary()->get_meta_desc($post->ID), $post);
        if ($desc === '' && $fallback && $post->post_password === '') {
            $desc = self::trim_text($post->post_excerpt !== '' ? $post->post_excerpt : strip_shortcodes($post->post_content), 155);
        }
        return $desc;
    }

    /**
     * Plain text, entities decoded, cut at a word boundary.
     * @param int $max
     * @param string $text
     */
    public static function trim_text($text, $max): string {
        $text = wp_strip_all_tags(excerpt_remove_blocks((string) $text), true);
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (mb_strlen($text) <= $max) return $text;
        $cut = mb_substr($text, 0, $max);
        $sp  = mb_strrpos($cut, ' ');
        return rtrim(($sp > $max * 0.6 ? mb_substr($cut, 0, $sp) : $cut), " ,;:.-") . '…';
    }

    /**
     * Resolves title/description template variables that the Yoast (%%title%%), Rank Math
     * (%title%) and AIOSEO (#post_title) importers copied verbatim. Unknown variables are
     * removed rather than shown to searchers as literal "%%sep%%".
     * @param WP_Post|null $post
     * @param string $text
     */
    public static function expand_vars($text, $post = null): string {
        $text = (string) $text;
        if ($text === '' || (strpos($text, '%') === false && strpos($text, '#') === false)) return $text;
        $post = $post ? get_post($post) : null;
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
        $sep  = apply_filters('document_title_separator', '-');
        $cat  = '';
        if ($post) {
            $cats = get_the_category($post->ID);
            if ($cats) $cat = $cats[0]->name;
        }
        $vals = [
            'title'            => $post ? html_entity_decode(get_the_title($post), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '',
            'sitename'         => get_bloginfo('name'),
            'sitedesc'         => get_bloginfo('description'),
            'sep'              => $sep,
            'excerpt'          => $post ? self::trim_text($post->post_excerpt !== '' ? $post->post_excerpt : $post->post_content, 155) : '',
            'category'         => $cat,
            'primary_category' => $cat,
            'currentyear'      => wp_date('Y'),
            'currentmonth'     => wp_date('F'),
            'date'             => $post ? get_the_date('', $post) : '',
            'modified'         => $post ? get_the_modified_date('', $post) : '',
            'name'             => $post ? get_the_author_meta('display_name', (int) $post->post_author) : '',
            'page'             => '',
        ];
        $aliases = [
            'post_title' => 'title', 'site_title' => 'sitename', 'tagline' => 'sitedesc', 'separator_sa' => 'sep',
            'post_excerpt' => 'excerpt', 'current_year' => 'currentyear', 'current_month' => 'currentmonth',
            'post_date' => 'date', 'author_name' => 'name', 'categories' => 'category', 'seo_title' => 'title',
        ];
        $lookup = function ($name) use ($vals, $aliases) {
            $name = strtolower($name);
            if (isset($aliases[$name])) $name = $aliases[$name];
            return $vals[$name] ?? '';
        };
        // Yoast %%var%% then Rank Math %var% / %var(arg)%.
        $text = preg_replace_callback('/%%([a-z0-9_]+)%%/i', function ($m) use ($lookup) { return $lookup($m[1]); }, $text);
        $text = preg_replace_callback('/%([a-z][a-z0-9_]*)(?:\([^)]*\))?%/i', function ($m) use ($lookup) { return $lookup($m[1]); }, $text);
        // AIOSEO #tags - only known names, so real hashtags survive.
        $known = implode('|', array_map('preg_quote', array_merge(array_keys($vals), array_keys($aliases))));
        $text = preg_replace_callback('/#(' . $known . ')\b/i', function ($m) use ($lookup) { return $lookup($m[1]); }, $text);
        // Tidy separators left dangling by empty variables.
        $q = preg_quote($sep, '/');
        $text = preg_replace('/\s+/u', ' ', $text);
        $text = preg_replace('/(?:\s*' . $q . '\s*){2,}/u', ' ' . $sep . ' ', $text);
        return trim(preg_replace('/^\s*' . $q . '\s*|\s*' . $q . '\s*$/u', '', $text));
    }

    /**
     * Share image: featured image → default share image → org logo → site icon.
     * @param WP_Post|int|null $post
     * @return array<string, mixed>|null
     */
    public static function share_image($post = null) {
        $id = 0;
        if ($post && has_post_thumbnail($post)) $id = (int) get_post_thumbnail_id($post);
        if ($id) {
            $src = wp_get_attachment_image_src($id, 'full');
            if ($src) {
                return ['url' => $src[0], 'width' => (int) $src[1], 'height' => (int) $src[2], 'alt' => (string) get_post_meta($id, '_wp_attachment_image_alt', true)];
            }
        }
        foreach ([get_option('bps_default_og_image', ''), get_option('bps_org_logo', ''), get_site_icon_url(512)] as $url) {
            if ($url) return ['url' => $url, 'width' => 0, 'height' => 0, 'alt' => ''];
        }
        return null;
    }

    /** "@handle" from an x.com / twitter.com URL in the social profiles list. */
    public static function twitter_handle(): string {
        foreach (self::social_profiles() as $url) {
            if (preg_match('#^https?://(?:www\.)?(?:x|twitter)\.com/([A-Za-z0-9_]{1,15})/?$#', $url, $m)) return '@' . $m[1];
        }
        return '';
    }

    /**
     * @return array<mixed>
     */
    public static function social_profiles(): array {
        $raw = (string) get_option('bps_social_profiles', '');
        $urls = array_filter(array_map('trim', preg_split('/[\r\n]+/', $raw)));
        return array_values(array_filter(array_map('esc_url_raw', $urls)));
    }

    /**
     * Page N of a paginated listing, using the site's permalink style.
     * @param mixed $base
     * @param int $page
     * @return mixed
     */
    public static function paged_url($base, $page) {
        if ($page < 2) return $base;
        global $wp_rewrite;
        if ($wp_rewrite && $wp_rewrite->using_permalinks() && strpos($base, '?') === false) {
            return user_trailingslashit(trailingslashit($base) . $wp_rewrite->pagination_base . '/' . $page, 'paged');
        }
        return add_query_arg('paged', $page, $base);
    }

    private static function current_page(): int {
        return max(1, (int) get_query_var('paged'), (int) get_query_var('page'));
    }

    /* ------------------------------------------------------------------ head */

    public static function output(): void {
        if (!self::active()) return;
        // Another plugin's screen inside a host page (forum topic, member profile): not ours.
        if (self::is_virtual_view()) return;

        // We emit our own canonical on every page type we handle. Core's rel_canonical()
        // (wp_head @ 10, singular only) would otherwise print a second, possibly
        // disagreeing tag. We run at priority 1, so removing it here is in time.
        remove_action('wp_head', 'rel_canonical');

        if (is_front_page()) {
            self::output_homepage();
            return;
        }
        // Separate blog page (Settings → Reading "Posts page"): homepage-style tags with
        // the blog-page permalink for the canonical, not home_url('/').
        if (is_home()) {
            self::output_homepage(get_permalink((int) get_option('page_for_posts')));
            return;
        }
        if (is_author() || is_post_type_archive()) {
            self::output_archive();
            return;
        }
        // Term archives are handled by BPS_Term_SEO; search/date/404 stay silent (noindexed).
        if (!is_singular()) return;

        $post = get_queried_object();
        if (!$post instanceof WP_Post) return;

        $a = BPS_Adapter_Factory::primary();
        $desc = self::meta_desc($post);
        $canonical = $a->get_canonical($post->ID);
        $url = get_permalink($post->ID);
        // Paginated posts (<!--nextpage-->) canonicalise to their own page.
        $page = (int) get_query_var('page');
        if ($page > 1) {
            $url = get_option('permalink_structure') && strpos($url, '?') === false
                ? trailingslashit($url) . user_trailingslashit((string) $page, 'single_paged')
                : add_query_arg('page', $page, $url);
        }
        $url = self::with_query_loop_page((string) $url);
        $title = self::seo_title($post) ?: html_entity_decode(get_the_title($post->ID), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $img = self::share_image($post);

        echo "\n<!-- BinaryPH AI SEO -->\n";
        if ($desc) echo '<meta name="description" content="' . esc_attr($desc) . '">' . "\n";
        echo '<link rel="canonical" href="' . esc_url($canonical ?: $url) . '">' . "\n";

        if (get_option('bps_og_tags_enabled', '1') === '1') {
            $is_article = !in_array($post->post_type, ['page', 'product'], true);
            self::og_common($is_article ? 'article' : 'website', $title, $desc, $canonical ?: $url, $img);
            if ($is_article) {
                echo '<meta property="article:published_time" content="' . esc_attr(gmdate('c', strtotime($post->post_date_gmt . ' +0000'))) . '">' . "\n";
                echo '<meta property="article:modified_time" content="' . esc_attr(gmdate('c', strtotime($post->post_modified_gmt . ' +0000'))) . '">' . "\n";
                $cats = get_the_category($post->ID);
                if ($cats) echo '<meta property="article:section" content="' . esc_attr($cats[0]->name) . '">' . "\n";
            }
        }
        echo "<!-- /BinaryPH AI SEO -->\n";
    }

    /**
     * @param bool|string $url
     */
    public static function output_homepage($url = ''): void {
        $front_id = (int) get_option('page_on_front');
        $static   = is_front_page() && get_option('show_on_front') === 'page' && $front_id;
        // A static front page's own SEO fields (metabox) win over the site tagline.
        $desc  = $static ? self::meta_desc($front_id, false) : '';
        $title = $static ? self::seo_title($front_id) : '';
        if ($desc === '') $desc = get_bloginfo('description');
        if ($title === '') $title = get_bloginfo('name');
        if (!$url) $url = home_url('/');
        $url = self::with_query_loop_page((string) self::paged_url($url, self::current_page()));

        echo "\n<!-- BinaryPH AI SEO -->\n";
        if ($desc) echo '<meta name="description" content="' . esc_attr($desc) . '">' . "\n";
        echo '<link rel="canonical" href="' . esc_url($url) . '">' . "\n";
        if (get_option('bps_og_tags_enabled', '1') === '1') {
            self::og_common('website', $title, $desc, $url, self::share_image($static ? $front_id : null));
        }
        echo "<!-- /BinaryPH AI SEO -->\n";
    }

    /** Author and post-type archives: self-referencing (page-aware) canonical + OG. */
    private static function output_archive(): void {
        if (is_author()) {
            $author = get_queried_object();
            if (!$author instanceof WP_User) return;
            $base  = get_author_posts_url($author->ID);
            $title = $author->display_name;
            $desc  = self::trim_text(get_the_author_meta('description', $author->ID), 155);
        } else {
            $type = get_query_var('post_type');
            if (is_array($type)) $type = reset($type);
            $base = get_post_type_archive_link($type);
            $obj  = get_post_type_object($type);
            if (!$base || !$obj) return;
            $title = $obj->labels->name;
            $desc  = self::trim_text($obj->description, 155);
        }
        $url = self::with_query_loop_page((string) self::paged_url($base, self::current_page()));
        echo "\n<!-- BinaryPH AI SEO -->\n";
        if ($desc) echo '<meta name="description" content="' . esc_attr($desc) . '">' . "\n";
        echo '<link rel="canonical" href="' . esc_url($url) . '">' . "\n";
        if (get_option('bps_og_tags_enabled', '1') === '1') {
            self::og_common(is_author() ? 'profile' : 'website', $title, $desc, $url, self::share_image());
        }
        echo "<!-- /BinaryPH AI SEO -->\n";
    }

    /**
     * Open Graph + Twitter Card tags shared by every page type.
     * @param mixed $desc
     * @param mixed $img
     * @param mixed $title
     * @param string $type
     * @param mixed $url
     */
    public static function og_common($type, $title, $desc, $url, $img): void {
        echo '<meta property="og:locale" content="' . esc_attr(get_locale()) . '">' . "\n";
        echo '<meta property="og:type" content="' . esc_attr($type) . '">' . "\n";
        echo '<meta property="og:title" content="' . esc_attr($title) . '">' . "\n";
        if ($desc) echo '<meta property="og:description" content="' . esc_attr($desc) . '">' . "\n";
        echo '<meta property="og:url" content="' . esc_url($url) . '">' . "\n";
        echo '<meta property="og:site_name" content="' . esc_attr(get_bloginfo('name')) . '">' . "\n";
        if ($img) {
            echo '<meta property="og:image" content="' . esc_url($img['url']) . '">' . "\n";
            if ($img['width'] && $img['height']) {
                echo '<meta property="og:image:width" content="' . (int) $img['width'] . '">' . "\n";
                echo '<meta property="og:image:height" content="' . (int) $img['height'] . '">' . "\n";
            }
            if ($img['alt'] !== '') echo '<meta property="og:image:alt" content="' . esc_attr($img['alt']) . '">' . "\n";
        }
        echo '<meta name="twitter:card" content="' . esc_attr($img ? 'summary_large_image' : 'summary') . '">' . "\n";
        $handle = self::twitter_handle();
        if ($handle) echo '<meta name="twitter:site" content="' . esc_attr($handle) . '">' . "\n";
        echo '<meta name="twitter:title" content="' . esc_attr($title) . '">' . "\n";
        if ($desc) echo '<meta name="twitter:description" content="' . esc_attr($desc) . '">' . "\n";
        if ($img) echo '<meta name="twitter:image" content="' . esc_url($img['url']) . '">' . "\n";
    }

    /* ------------------------------------------------------------------ title */

    /**
     * @param mixed $parts
     * @return mixed
     */
    public static function filter_title($parts) {
        if (!self::active() || !is_singular() || self::is_virtual_view()) return $parts;
        $custom = self::seo_title(get_queried_object());
        if ($custom) $parts['title'] = $custom;
        return $parts;
    }

    /**
     * @param string $title
     * @return mixed
     */
    public static function pre_title($title) {
        if (!self::active() || !is_singular() || self::is_virtual_view()) return $title;
        $custom = self::seo_title(get_queried_object());
        if ($custom) {
            // An imported template that already carries the site name stands alone.
            if (stripos($custom, get_bloginfo('name')) !== false) return $custom;
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- 'document_title_separator' is a WordPress core filter; we re-apply it so themes/plugins customising the separator continue to work for our SEO titles.
            $sep = apply_filters('document_title_separator', '-');
            return $custom . " $sep " . get_bloginfo('name');
        }
        return $title;
    }
}
