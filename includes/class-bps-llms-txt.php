<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * /llms.txt generator - a markdown map of the site for LLMs and AI agents.
 * Spec: https://llmstxt.org/ - H1 site name, blockquote summary, H2 sections of
 * "- [title](url): description" links, and an "## Optional" section for skippable extras.
 * When Markdown copies are on (BPS_Markdown) links point at the .md versions, as the
 * spec recommends, so agents fetch clean text instead of theme HTML.
 */
class BPS_LLMS_Txt {

    public static function init(): void {
        if (get_option('bps_llms_txt_enabled', '1') !== '1') return;
        add_action('init', [__CLASS__, 'add_rewrite']);
        // Priority 0: before core's redirect_canonical, which would otherwise 301
        // /llms.txt → /llms.txt/ on sites whose permalinks end in a slash.
        add_action('template_redirect', [__CLASS__, 'maybe_serve'], 0);
        add_action('wp_head', [__CLASS__, 'head_link'], 3);
    }

    public static function add_rewrite(): void {
        add_rewrite_rule('^llms\.txt$', 'index.php?bps_llms=1', 'top');
        add_rewrite_tag('%bps_llms%', '([01])');
    }

    public static function head_link(): void {
        // A static llms.txt (a host feature or another plugin) is what the server answers with;
        // pointing at it a second time would only duplicate that tool's own link.
        if (is_front_page() && self::static_file() === '') echo '<link rel="describedby" type="text/markdown" href="' . esc_url(home_url('/llms.txt')) . '">' . "\n";
    }

    /**
     * Path of an llms.txt file in the site root, or ''. The web server serves such a file
     * before WordPress runs, so it replaces ours (Hostinger's LLM Optimization writes one).
     */
    public static function static_file(): string {
        static $found = null;
        if ($found !== null) return $found;
        $roots = [ABSPATH];
        $doc = isset($_SERVER['DOCUMENT_ROOT']) ? sanitize_text_field(wp_unslash($_SERVER['DOCUMENT_ROOT'])) : '';
        if ($doc !== '') $roots[] = trailingslashit($doc) . ltrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        $found = '';
        foreach ($roots as $root) {
            $file = trailingslashit($root) . 'llms.txt';
            if (is_file($file)) {
                $found = $file;
                break;
            }
        }
        return $found;
    }

    /** Admin notice markup for when a static llms.txt replaces ours ('' when none). */
    public static function static_file_notice(): string {
        if (self::static_file() === '') return '';
        return '<p class="description bps-llms-static" style="color:var(--bps-warning)">'
            . esc_html__('A file named llms.txt in your site\'s root folder is served instead of this one. It is usually created by your host (for example Hostinger\'s LLM Optimization) or another plugin. While that file exists, this plugin\'s llms.txt and its link in your pages stay off; remove the file or switch off the tool that creates it to use this one.', 'binaryph-ai-seo')
            . '</p>';
    }

    public static function maybe_serve(): void {
        $request_uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '/';
        $path = trim((string) wp_parse_url($request_uri, PHP_URL_PATH), '/');
        $home = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($home !== '' && strpos($path, $home . '/') === 0) $path = substr($path, strlen($home) + 1);
        if ($path !== 'llms.txt' && (int) get_query_var('bps_llms') !== 1) return;

        status_header(200);
        header('Content-Type: text/markdown; charset=' . get_bloginfo('charset'));
        header('X-Robots-Tag: noindex, follow', true);
        // Cached 12h: this is a public endpoint advertised to AI crawlers.
        // Busted on publish/delete and when the intro option changes (hooks below).
        $body = get_transient('bps_llms_txt');
        if (!is_string($body) || $body === '') {
            $body = self::build_markdown();
            set_transient('bps_llms_txt', $body, 12 * HOUR_IN_SECONDS);
        }
        // Plain Markdown, not HTML - HTML-escaping would corrupt it. Sent as text/markdown.
        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    /**
     * @param mixed $text
     */
    private static function plain($text): string {
        $text = html_entity_decode(wp_strip_all_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * @param mixed $post
     */
    private static function link_line($post): string {
        $title = str_replace(['[', ']'], ['\\[', '\\]'], self::plain(get_the_title($post)));
        if ($title === '') return '';
        $url = class_exists('BPS_Markdown') && BPS_Markdown::enabled() ? BPS_Markdown::url_for($post) : '';
        if ($url === '') $url = get_permalink($post);
        $desc = BPS_Native_Output::meta_desc($post);
        $desc = $desc !== '' ? ': ' . self::plain(wp_trim_words($desc, 30, '…')) : '';
        return "- [{$title}](" . $url . "){$desc}\n";
    }

    /**
     * Published, public, indexable posts of one type.
     * @param array<mixed> $args
     * @param int $limit
     * @param string $type
     * @return array<int, int|WP_Post>
     */
    private static function posts($type, $limit, $args = []) {
        return get_posts(array_merge([
            'post_type'        => $type,
            'posts_per_page'   => $limit,
            'post_status'      => 'publish',
            'has_password'     => false,
            'suppress_filters' => false,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- noindex content must stay out of the AI index; bounded by posts_per_page.
            'meta_query'       => [
                'relation' => 'OR',
                ['key' => '_bps_noindex', 'compare' => 'NOT EXISTS'],
                ['key' => '_bps_noindex', 'value' => '1', 'compare' => '!='],
            ],
        ], $args));
    }

    public static function build_markdown(): string {
        $site_name = self::plain(get_bloginfo('name'));
        $tagline   = self::plain(get_bloginfo('description'));
        $intro     = trim((string) get_option('bps_llms_txt_intro', ''));
        if ($intro === '') {
            /* translators: %s: site name */
            $intro = $tagline ?: sprintf(__('Information about %s.', 'binaryph-ai-seo'), $site_name);
        }

        $out  = "# {$site_name}\n\n";
        $out .= '> ' . preg_replace('/\s*\n\s*/', ' ', $intro) . "\n\n";
        $org = self::plain(get_option('bps_org_name', ''));
        if ($org && $org !== $site_name) {
            /* translators: %s: organization name */
            $out .= sprintf(__('Published by %s.', 'binaryph-ai-seo'), $org) . "\n\n";
        }

        $limits = (array) apply_filters('bps_llms_txt_limits', ['page' => 30, 'post' => 50, 'default' => 30]);
        $sections = [
            'page' => __('Key pages', 'binaryph-ai-seo'),
            'post' => __('Recent posts', 'binaryph-ai-seo'),
        ];
        foreach (get_post_types(['public' => true], 'objects') as $type => $obj) {
            if ($type === 'attachment' || isset($sections[$type])) continue;
            $sections[$type] = $obj->labels->name;
        }
        foreach ($sections as $type => $label) {
            $limit = (int) ($limits[$type] ?? $limits['default'] ?? 30);
            $args  = $type === 'page' ? ['orderby' => 'menu_order title', 'order' => 'ASC'] : [];
            $lines = '';
            foreach (self::posts($type, $limit, $args) as $p) $lines .= self::link_line($p);
            if ($lines !== '') $out .= "## {$label}\n\n{$lines}\n";
        }

        // Topic map: the busiest categories tell an LLM what the site is about.
        $cats = get_terms(['taxonomy' => 'category', 'hide_empty' => true, 'orderby' => 'count', 'order' => 'DESC', 'number' => 15]);
        if (!is_wp_error($cats) && count($cats) > 1) {
            $out .= '## ' . __('Topics', 'binaryph-ai-seo') . "\n\n";
            foreach ($cats as $c) {
                $link = get_term_link($c);
                if (is_wp_error($link)) continue;
                $desc = self::plain(term_description($c->term_id));
                $out .= '- [' . str_replace(['[', ']'], ['\\[', '\\]'], self::plain($c->name)) . "]({$link})" . ($desc !== '' ? ': ' . wp_trim_words($desc, 20, '…') : '') . "\n";
            }
            $out .= "\n";
        }

        $out .= '## ' . __('Optional', 'binaryph-ai-seo') . "\n\n";
        $sitemap = class_exists('BPS_Sitemap') ? BPS_Sitemap::url() : '';
        if ($sitemap) $out .= '- [' . __('XML sitemap', 'binaryph-ai-seo') . "]({$sitemap}): " . __('every public URL on the site', 'binaryph-ai-seo') . "\n";
        $out .= '- [' . __('RSS feed', 'binaryph-ai-seo') . '](' . get_feed_link() . '): ' . __('latest posts', 'binaryph-ai-seo') . "\n";
        if (class_exists('BPS_Markdown') && BPS_Markdown::enabled()) {
            $out .= "\n" . __('Append .md to any post or page URL for a Markdown version.', 'binaryph-ai-seo') . "\n";
        }

        return (string) apply_filters('bps_llms_txt', $out);
    }
}

// Flush rewrite rules whenever the llms.txt toggle changes.
add_action('update_option_bps_llms_txt_enabled', function () {
    set_transient('bps_flush_rewrites', 1, MINUTE_IN_SECONDS);
    delete_transient('bps_llms_txt');
});

// Content changes invalidate the cached document. transition_post_status catches every
// direction - publish, unpublish (publish → draft/private/pending), trash - where a
// save_post gate on the NEW status missed unpublishing entirely. Autosaves/revisions
// never transition a real post's status, so no thrash guard is needed here.
add_action('transition_post_status', function ($new_status, $old_status, $post) {
    if ($new_status === 'publish' || $old_status === 'publish') {
        delete_transient('bps_llms_txt');
    }
}, 10, 3);
add_action('deleted_post', function () {
    delete_transient('bps_llms_txt');
});
foreach (['update_option_bps_llms_txt_intro', 'update_option_bps_markdown_enabled', 'update_option_blogname', 'update_option_blogdescription'] as $bps_llms_hook) {
    add_action($bps_llms_hook, function () {
        delete_transient('bps_llms_txt');
    });
}
unset($bps_llms_hook);
