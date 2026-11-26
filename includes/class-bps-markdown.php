<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMDocument API property names (childNodes, tagName, textContent…).

/**
 * Markdown versions of public posts/pages for AI agents (llmstxt.org convention):
 * append ".md" to any post URL - /2026/09/30/my-post/ → /2026/09/30/my-post.md - or use
 * ?bps_format=md on sites with plain permalinks. Clean text with YAML front matter is far
 * cheaper and more reliable for LLMs to read than theme HTML.
 *
 * The Markdown copy is marked noindex and carries a canonical Link header pointing at the
 * HTML page, so it never competes with the real page in search.
 */
class BPS_Markdown {

    public static function init(): void {
        if (!self::enabled()) return;
        add_action('template_redirect', [__CLASS__, 'maybe_serve'], 0);
        add_action('template_redirect', [__CLASS__, 'link_header'], 1);
        add_action('wp_head', [__CLASS__, 'head_link'], 3);
    }

    public static function enabled(): bool {
        return get_option('bps_markdown_enabled', '1') === '1';
    }

    /**
     * Markdown URL for a post, or '' when the post is not eligible.
     * @param mixed $post
     * @return string
     */
    public static function url_for($post) {
        $post = get_post($post);
        if (!self::eligible($post)) return '';
        $permalink = get_permalink($post);
        if (!$permalink) return '';
        // Static front page: its permalink is the bare home URL, which has no slug to suffix.
        if (!get_option('permalink_structure') || untrailingslashit($permalink) === untrailingslashit(home_url())) {
            return add_query_arg('bps_format', 'md', $permalink);
        }
        $parts = wp_parse_url($permalink);
        $path  = untrailingslashit($parts['path'] ?? '');
        if ($path === '') return add_query_arg('bps_format', 'md', $permalink);
        $url = ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path . '.md';
        return isset($parts['query']) ? $url . '?' . $parts['query'] : $url;
    }

    /**
     * @param WP_Post|null $post
     * @return bool
     */
    public static function eligible($post) {
        if (!$post instanceof WP_Post) return false;
        if ($post->post_status !== 'publish' || $post->post_password !== '') return false;
        if ($post->post_type === 'attachment' || !is_post_type_viewable($post->post_type)) return false;
        if (BPS_Adapter_Factory::primary()->get_noindex($post->ID)) return false;
        return (bool) apply_filters('bps_markdown_eligible', true, $post);
    }

    public static function head_link(): void {
        if (!is_singular() || BPS_Native_Output::is_virtual_view()) return;
        $url = self::url_for(get_queried_object());
        if ($url) echo '<link rel="alternate" type="text/markdown" href="' . esc_url($url) . '">' . "\n";
    }

    /**
     * The same alternate as an HTTP Link header, so an agent sees the Markdown copy from a
     * HEAD request or the response headers alone, without parsing the HTML. The .md response
     * never gets here: maybe_serve() (priority 0) exits after sending it. No content
     * negotiation on Accept: page caches that ignore Vary would hand Markdown to browsers.
     */
    public static function link_header(): void {
        if (!is_singular() || headers_sent() || BPS_Native_Output::is_virtual_view()) return;
        $url = self::url_for(get_queried_object());
        if ($url) header('Link: <' . esc_url_raw($url) . '>; rel="alternate"; type="text/markdown"', false);
    }

    public static function maybe_serve(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only format switch.
        $format = isset($_GET['bps_format']) ? sanitize_key(wp_unslash($_GET['bps_format'])) : '';
        $post = null;
        if ($format === 'md') {
            // Not on another plugin's screen inside a host page: that URL is not this post.
            $post = is_singular() && !BPS_Native_Output::is_virtual_view() ? get_queried_object() : null;
        } else {
            $uri  = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
            $path = (string) wp_parse_url($uri, PHP_URL_PATH);
            if (substr($path, -3) !== '.md' || strlen($path) < 5) return;
            $html_url = home_url(substr($path, 0, -3));
            // url_to_postid() matches against rewrite rules, which accept both slash forms.
            $home_path = (string) wp_parse_url(home_url(), PHP_URL_PATH);
            if ($home_path !== '' && strpos($path, $home_path) === 0) {
                $html_url = home_url(substr($path, strlen($home_path), -3));
            }
            $id = url_to_postid(trailingslashit($html_url));
            if (!$id) $id = url_to_postid($html_url);
            $post = $id ? get_post($id) : null;
            // The .md must map back onto the post's real permalink - otherwise any path
            // ending in a matching slug fragment could serve content.
            if ($post && untrailingslashit(get_permalink($post)) !== untrailingslashit($html_url)) $post = null;
        }
        // Not ours (or not eligible): let WordPress render its normal page / 404.
        if (!$post instanceof WP_Post || !self::eligible($post)) return;

        $body = self::render($post);
        status_header(200);
        // WordPress resolved /x.md as a 404 and already sent no-cache headers; this is a
        // normal cacheable document.
        header_remove('Expires');
        header_remove('Pragma');
        header('Cache-Control: public, max-age=3600', true);
        header('Content-Type: text/markdown; charset=utf-8');
        header('X-Robots-Tag: noindex, follow', true);
        header('Link: <' . esc_url_raw(get_permalink($post)) . '>; rel="canonical"', false);
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', strtotime($post->post_modified_gmt . ' +0000')) . ' GMT');
        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/markdown body, not HTML.
        exit;
    }

    /**
     * @param WP_Post $post
     */
    public static function render($post): string {
        $cache_key = 'bps_md_' . $post->ID . '_' . md5($post->post_modified_gmt . BINARYPH_AI_SEO_VERSION);
        $cached = get_transient($cache_key);
        if (is_string($cached) && $cached !== '') return $cached;

        $GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the_content filters read the global post.
        setup_postdata($post);
        $html = apply_filters('the_content', get_the_content(null, false, $post)); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
        wp_reset_postdata();
        // The auto-displayed FAQ is appended only inside the main loop, which a .md request
        // never enters - add it here so the Markdown copy matches the page.
        if (get_option('bps_faq_display', '0') === '1' && class_exists('BPS_Schema_Extra') && !has_shortcode($post->post_content, 'bps_faq')) {
            $html .= BPS_Schema_Extra::faq_html($post->ID);
        }

        $desc  = BPS_Native_Output::meta_desc($post, false);
        $title = html_entity_decode(get_the_title($post), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $front = [
            'title'         => $title,
            'url'           => get_permalink($post),
            'description'   => $desc,
            'author'        => get_the_author_meta('display_name', (int) $post->post_author),
            'published'     => gmdate('c', strtotime($post->post_date_gmt . ' +0000')),
            'modified'      => gmdate('c', strtotime($post->post_modified_gmt . ' +0000')),
        ];
        $terms = [];
        foreach (get_object_taxonomies($post->post_type, 'objects') as $tax) {
            if (!$tax->public) continue;
            $names = wp_get_post_terms($post->ID, $tax->name, ['fields' => 'names']);
            // Term names are stored with HTML entities; Markdown front matter is plain text.
            if (!is_wp_error($names)) $terms = array_merge($terms, array_map(['BPS_Schema', 'plain'], $names));
        }

        $out = "---\n";
        foreach ($front as $k => $v) {
            if ($v === '' || $v === null) continue;
            $out .= $k . ': ' . self::yaml($v) . "\n";
        }
        if ($terms) $out .= 'tags: [' . implode(', ', array_map([__CLASS__, 'yaml'], array_unique($terms))) . "]\n";
        $out .= "---\n\n# " . $title . "\n\n";
        $out .= trim(self::html_to_markdown($html)) . "\n";

        set_transient($cache_key, $out, DAY_IN_SECONDS);
        return $out;
    }

    /**
     * @param mixed $v
     */
    private static function yaml($v): string {
        return '"' . str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', ' ', ''], (string) $v) . '"';
    }

    /**
     * Small, dependency-free HTML → Markdown converter covering what post content actually
     * contains: headings, paragraphs, emphasis, links, images, lists (nested), quotes,
     * code, tables, rules. Scripts, styles, forms and embeds' chrome are dropped.
     * @param mixed $html
     * @return string|null
     */
    public static function html_to_markdown($html) {
        $html = trim((string) $html);
        if ($html === '') return '';
        $prev = libxml_use_internal_errors(true);
        $dom  = new DOMDocument();
        $dom->loadHTML('<?xml encoding="utf-8"?><div id="bps-md-root">' . $html . '</div>', LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $dom->getElementById('bps-md-root');
        if (!$root) return wp_strip_all_tags($html);
        $md = self::children($root, 0);
        $md = preg_replace("/[ \t]+\n/", "\n", $md);
        return preg_replace("/\n{3,}/", "\n\n", $md);
    }

    /**
     * @param mixed $depth
     * @param mixed $node
     */
    private static function children($node, $depth): string {
        $out = '';
        foreach ($node->childNodes as $child) $out .= self::node($child, $depth);
        return $out;
    }

    /**
     * @param DOMElement $node
     */
    private static function inline($node): string {
        return trim(preg_replace('/\s+/u', ' ', self::children($node, 0)));
    }

    /**
     * @param mixed $depth
     * @param mixed $n
     * @return string
     */
    private static function node($n, $depth) {
        if ($n instanceof DOMText) {
            $text = preg_replace('/\s+/u', ' ', $n->wholeText);
            return str_replace(['*', '_', '`'], ['\\*', '\\_', '\\`'], $text);
        }
        if (!$n instanceof DOMElement) return '';
        $tag = strtolower($n->tagName);
        switch ($tag) {
            case 'script':
            case 'style':
            case 'noscript':
            case 'form':
            case 'button':
            case 'input':
            case 'select':
            case 'textarea':
            case 'svg':
            case 'template':
            case 'nav':
                return '';
            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                $level = (int) substr($tag, 1);
                return "\n\n" . str_repeat('#', min(6, $level + ($level === 1 ? 1 : 0))) . ' ' . self::inline($n) . "\n\n";
            case 'p':
                $t = self::inline($n);
                return $t === '' ? '' : "\n\n" . $t . "\n\n";
            case 'br':
                return "  \n";
            case 'hr':
                return "\n\n---\n\n";
            case 'strong':
            case 'b':
                $t = self::inline($n);
                return $t === '' ? '' : '**' . $t . '**';
            case 'em':
            case 'i':
                $t = self::inline($n);
                return $t === '' ? '' : '*' . $t . '*';
            case 'code':
                if ($n->parentNode instanceof DOMElement && strtolower($n->parentNode->tagName) === 'pre') return $n->textContent;
                return '`' . str_replace('`', '\\`', $n->textContent) . '`';
            case 'pre':
                return "\n\n```\n" . rtrim($n->textContent) . "\n```\n\n";
            case 'a':
                $href = trim($n->getAttribute('href'));
                $t = self::inline($n);
                if ($href === '' || strpos($href, 'javascript:') === 0) return $t;
                if ($t === '') return '';
                return '[' . str_replace([']', '['], ['\\]', '\\['], $t) . '](' . str_replace([' ', ')'], ['%20', '%29'], $href) . ')';
            case 'img':
                $src = $n->getAttribute('src');
                if ($src === '' || strpos($src, 'data:') === 0) return '';
                return '![' . str_replace([']', '['], '', $n->getAttribute('alt')) . '](' . str_replace([' ', ')'], ['%20', '%29'], $src) . ')';
            case 'iframe':
                $src = $n->getAttribute('src');
                return $src ? "\n\n[" . ($n->getAttribute('title') ?: __('Embedded content', 'binaryph-ai-seo')) . '](' . $src . ")\n\n" : '';
            case 'blockquote':
                $inner = trim(self::children($n, $depth));
                return "\n\n" . preg_replace('/^/m', '> ', $inner) . "\n\n";
            case 'ul':
            case 'ol':
                $out = "\n";
                $i = 1;
                foreach ($n->childNodes as $li) {
                    if (!$li instanceof DOMElement || strtolower($li->tagName) !== 'li') continue;
                    $bullet = $tag === 'ol' ? ($i++) . '. ' : '- ';
                    $body = trim(self::children($li, $depth + 1));
                    $body = preg_replace("/\n{2,}/", "\n", $body);
                    $body = str_replace("\n", "\n" . str_repeat('  ', $depth + 1), $body);
                    // Nested lists get their indent from the parent item's continuation lines.
                    $out .= $bullet . $body . "\n";
                }
                return $depth === 0 ? "\n" . $out . "\n" : $out;
            case 'table':
                return self::table($n);
            case 'figcaption':
                $t = self::inline($n);
                return $t === '' ? '' : "\n\n*" . $t . "*\n\n";
            case 'li':
                return self::children($n, $depth);
            default:
                $block = in_array($tag, ['div', 'section', 'article', 'figure', 'header', 'footer', 'aside', 'main', 'details', 'summary', 'dl', 'dt', 'dd'], true);
                $inner = self::children($n, $depth);
                return $block ? "\n\n" . $inner . "\n\n" : $inner;
        }
    }

    /**
     * @param DOMElement $table
     */
    private static function table($table): string {
        $rows = [];
        foreach ($table->getElementsByTagName('tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    $cells[] = str_replace('|', '\\|', self::inline($cell));
                }
            }
            if ($cells) $rows[] = $cells;
        }
        if (!$rows) return '';
        $cols = max(array_map('count', $rows));
        $out = "\n\n";
        foreach ($rows as $i => $cells) {
            $cells = array_pad($cells, $cols, '');
            $out .= '| ' . implode(' | ', $cells) . " |\n";
            if ($i === 0) $out .= '|' . str_repeat(' --- |', $cols) . "\n";
        }
        return $out . "\n";
    }
}

// Rendered copies are keyed on post_modified_gmt, so edits invalidate them naturally;
// deleting the post cleans up its transients' prefix lazily via expiry (1 day).
