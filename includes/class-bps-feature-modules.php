<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Bundled small features:
 *  - Site verification meta tags (Google, Bing, Yandex, Pinterest, Baidu, Norton)
 *  - GA4 snippet
 *  - Capitalize titles utility
 *  - Strip category base
 *  - Redirect attachments to parent
 *  - Nofollow / new-tab external links
 *  - Optimize archive pages (basic title + noindex toggles)
 */
class BPS_Feature_Modules {

    const VERIFY_KEYS = [
        'google'    => 'google-site-verification',
        'bing'      => 'msvalidate.01',
        'yandex'    => 'yandex-verification',
        'pinterest' => 'p:domain_verify',
        'baidu'     => 'baidu-site-verification',
        'norton'    => 'norton-safeweb-site-verification',
        'alexa'     => 'alexaVerifyID',
    ];

    public static function init() {
        // Verification meta — emit early so it sits at the top of <head>.
        add_action('wp_head', [__CLASS__, 'emit_verification'], 1);

        // GA4 snippet
        add_action('wp_head', [__CLASS__, 'emit_ga4'], 5);

        // Capitalize titles
        if (get_option('bps_capitalize_titles', '0') === '1') {
            add_filter('the_title', [__CLASS__, 'capitalize_title'], 10, 2);
        }

        // Strip category base
        if (get_option('bps_strip_category_base', '0') === '1') {
            add_action('init', [__CLASS__, 'strip_category_base']);
            add_filter('term_link', [__CLASS__, 'fix_category_link'], 10, 3);
        }

        // Redirect attachments to parent
        if (get_option('bps_redirect_attachments', '0') === '1') {
            add_action('template_redirect', [__CLASS__, 'redirect_attachments']);
        }

        // External link attributes
        if (get_option('bps_external_nofollow', '0') === '1' ||
            get_option('bps_external_newtab',   '0') === '1') {
            add_filter('the_content', [__CLASS__, 'process_external_links'], 99);
        }

        // Archive optimization (noindex empty / paginated / author / date / search archives)
        add_action('wp_head', [__CLASS__, 'maybe_emit_archive_noindex'], 1);
    }

    /* --------- Site verification --------- */

    public static function emit_verification() {
        foreach (self::VERIFY_KEYS as $key => $meta_name) {
            $code = trim((string) get_option('bps_verify_' . $key, ''));
            if ($code === '') continue;
            // Some users paste the entire meta tag; extract content="..."
            if (preg_match('/content=[\'"]([^\'"]+)[\'"]/i', $code, $m)) $code = $m[1];
            printf('<meta name="%s" content="%s" />' . "\n", esc_attr($meta_name), esc_attr($code));
        }
    }

    /* --------- GA4 --------- */

    public static function emit_ga4() {
        $id = trim((string) get_option('bps_ga4_id', ''));
        if (!$id || !preg_match('/^G-[A-Z0-9]{4,}$/i', $id)) return;
        if (get_option('bps_ga4_exclude_admins', '1') === '1' && current_user_can('manage_options')) return;
        $anonymize = get_option('bps_ga4_anon_ip', '1') === '1';

        wp_print_script_tag([
            'src'   => 'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode($id),
            'async' => true,
        ]);

        $config = "window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}"
                . "gtag('js',new Date());"
                . "gtag('config'," . wp_json_encode($id)
                . ($anonymize ? ",{'anonymize_ip':true}" : '')
                . ");";
        wp_print_inline_script_tag($config);
    }

    /* --------- Capitalize titles --------- */

    public static function capitalize_title($title, $post_id = 0) {
        if (is_admin() || empty($title)) return $title;
        $smalls = ['a','an','and','the','or','but','for','of','in','on','to','at','by','with','from','as','is','it','if','vs','via','per'];
        $words = preg_split('/(\s+)/u', $title, -1, PREG_SPLIT_DELIM_CAPTURE);
        $count = count($words);
        $result = [];
        $idx = 0;
        foreach ($words as $w) {
            if (preg_match('/^\s+$/u', $w)) { $result[] = $w; continue; }
            $lower = mb_strtolower($w);
            $is_first = $idx === 0;
            $is_last  = $idx === ($count - 1);
            if ($is_first || $is_last || !in_array($lower, $smalls, true)) {
                // Capitalize first character of the WORD (preserve rest e.g. "iPhone" stays "iPhone" if already mixed).
                if (!preg_match('/[A-Z]/u', $w)) {
                    $w = mb_strtoupper(mb_substr($lower, 0, 1)) . mb_substr($lower, 1);
                }
                $result[] = $w;
            } else {
                $result[] = $lower;
            }
            $idx++;
        }
        return implode('', $result);
    }

    /* --------- Strip category base --------- */

    public static function strip_category_base() {
        global $wp_rewrite;
        if (!$wp_rewrite || empty($wp_rewrite->extra_permastructs['category'])) return;
        $wp_rewrite->extra_permastructs['category']['struct'] = '%category%';
    }

    public static function fix_category_link($url, $term, $taxonomy) {
        if ($taxonomy !== 'category') return $url;
        return preg_replace('#/category/#', '/', $url, 1);
    }

    /* --------- Redirect attachments --------- */

    public static function redirect_attachments() {
        if (!is_attachment() || is_admin()) return;
        $post = get_post();
        if (!$post) return;
        $target = $post->post_parent ? get_permalink($post->post_parent) : home_url('/');
        if ($target) { wp_safe_redirect($target, 301); exit; }
    }

    /* --------- External link attributes --------- */

    public static function process_external_links($content) {
        if (!is_singular() || empty($content)) return $content;
        $home_host = wp_parse_url(home_url(), PHP_URL_HOST);
        $nofollow  = get_option('bps_external_nofollow', '0') === '1';
        $newtab    = get_option('bps_external_newtab',   '0') === '1';

        return preg_replace_callback(
            '/<a\s+([^>]*?)href=([\'"])([^\'"]+)\\2([^>]*)>/i',
            function ($m) use ($home_host, $nofollow, $newtab) {
                $url = $m[3];
                if (strpos($url, '#') === 0 || strpos($url, 'mailto:') === 0 || strpos($url, 'tel:') === 0) return $m[0];
                $host = wp_parse_url($url, PHP_URL_HOST);
                if (!$host || $host === $home_host) return $m[0];
                $attrs = trim($m[1] . ' ' . $m[4]);

                // Build new rel
                $rel_parts = [];
                if (preg_match('/\brel\s*=\s*[\'"]([^\'"]+)[\'"]/i', $attrs, $rm)) {
                    $rel_parts = preg_split('/\s+/', trim($rm[1]));
                    $attrs = preg_replace('/\brel\s*=\s*[\'"][^\'"]+[\'"]/i', '', $attrs);
                }
                if ($nofollow && !in_array('nofollow', $rel_parts, true)) $rel_parts[] = 'nofollow';
                if (!in_array('noopener', $rel_parts, true)) $rel_parts[] = 'noopener';
                if ($newtab && !in_array('noreferrer', $rel_parts, true)) $rel_parts[] = 'noreferrer';
                $attrs .= ' rel="' . esc_attr(implode(' ', array_unique(array_filter($rel_parts)))) . '"';

                if ($newtab && !preg_match('/\btarget\s*=/i', $attrs)) {
                    $attrs .= ' target="_blank"';
                }

                return '<a ' . trim($attrs) . ' href="' . esc_attr($url) . '">';
            },
            $content
        );
    }

    /* --------- Archive noindex --------- */

    public static function maybe_emit_archive_noindex() {
        if (is_admin()) return;
        $should = false;
        if (is_author() && get_option('bps_noindex_author', '0') === '1') $should = true;
        if (is_date()   && get_option('bps_noindex_date',   '1') === '1') $should = true;
        if (is_search() && get_option('bps_noindex_search', '1') === '1') $should = true;
        if (is_paged()  && get_option('bps_noindex_paged',  '0') === '1') $should = true;
        if ($should) echo '<meta name="robots" content="noindex,follow" />' . "\n";
    }
}
