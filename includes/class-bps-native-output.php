<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Outputs SEO head tags when our Native adapter is the source of truth.
 * Defers entirely if a third-party SEO plugin (Yoast/RM/AIOSEO) is the primary adapter.
 */
class BPS_Native_Output {
    public static function init() {
        add_action('wp_head', [__CLASS__, 'output'], 1);
        add_filter('document_title_parts', [__CLASS__, 'filter_title']);
        add_filter('pre_get_document_title', [__CLASS__, 'pre_title'], 9);
    }

    public static function active() {
        // Fail-safe: if the user picked Standalone but a third-party SEO plugin is
        // also active, both would emit canonical/OG/robots/description tags on the
        // same page. Suppress ours to keep the HTML valid; the admin notice
        // (BPS_Adapter_Factory::maybe_show_conflict_notice) tells them how to fix it.
        if (BPS_Adapter_Factory::has_third_party_conflict()) return false;
        $primary = BPS_Adapter_Factory::primary();
        return $primary instanceof BPS_Native_Adapter;
    }

    public static function output() {
        if (!self::active()) return;

        // We emit our own canonical on every page type we handle (front page, posts page,
        // and all singular content). WordPress core also registers rel_canonical() on
        // wp_head (priority 10) which fires on is_singular(), so without this removal a
        // standalone install would output TWO <link rel="canonical"> tags on every post/
        // page — and they disagree whenever the user sets a custom canonical. Remove the
        // core one now (we run at priority 1, before core's 10) so exactly one is emitted.
        remove_action('wp_head', 'rel_canonical');

        // Treat the homepage specially regardless of whether it's a static page or the
        // blog index. A static front Page would otherwise fall into the singular branch
        // below and emit `og:type=article` for the home, confusing social scrapers.
        if (is_front_page()) {
            self::output_homepage();
            return;
        }
        // Separate blog page (Settings → Reading "Posts page"): is_home() is true,
        // is_front_page() is false, is_singular() is false. Emit homepage-style tags
        // but use the blog-page permalink for the canonical, NOT home_url('/').
        if (is_home()) {
            self::output_homepage(get_permalink((int) get_option('page_for_posts')));
            return;
        }
        // Other non-singular pages (archives, term pages, search, 404, date archives):
        // term-SEO emits its own meta for taxonomy archives; WordPress core emits a
        // sensible canonical for the rest. We deliberately stay silent.
        if (!is_singular()) return;

        $post = get_queried_object();
        if (!$post) return;

        $a = BPS_Adapter_Factory::primary();
        $kw = $a->get_focus_kw($post->ID);
        $desc = $a->get_meta_desc($post->ID);
        $canonical = $a->get_canonical($post->ID);
        $noindex = $a->get_noindex($post->ID);

        $url = get_permalink($post->ID);
        $title = $a->get_seo_title($post->ID) ?: get_the_title($post->ID);
        $img = get_the_post_thumbnail_url($post->ID, 'full');

        echo "\n<!-- BinaryPH AI SEO -->\n";
        if ($desc) echo '<meta name="description" content="' . esc_attr($desc) . '">' . "\n";
        // noindex,follow (not nofollow): "Hide from Google" should de-index the page while
        // still letting crawlers follow its outbound links — matches the term/archive noindex
        // output and avoids stranding link equity.
        if ($noindex) echo '<meta name="robots" content="noindex,follow">' . "\n";
        echo '<link rel="canonical" href="' . esc_url($canonical ?: $url) . '">' . "\n";

        if (get_option('bps_og_tags_enabled', '1') === '1') {
            echo '<meta property="og:type" content="article">' . "\n";
            echo '<meta property="og:title" content="' . esc_attr($title) . '">' . "\n";
            if ($desc) echo '<meta property="og:description" content="' . esc_attr($desc) . '">' . "\n";
            echo '<meta property="og:url" content="' . esc_url($url) . '">' . "\n";
            echo '<meta property="og:site_name" content="' . esc_attr(get_bloginfo('name')) . '">' . "\n";
            if ($img) {
                echo '<meta property="og:image" content="' . esc_url($img) . '">' . "\n";
                $thumb_id = get_post_thumbnail_id($post->ID);
                $alt = $thumb_id ? get_post_meta($thumb_id, '_wp_attachment_image_alt', true) : '';
                if ($alt) echo '<meta property="og:image:alt" content="' . esc_attr($alt) . '">' . "\n";
            }
            echo '<meta name="twitter:card" content="' . esc_attr($img ? 'summary_large_image' : 'summary') . '">' . "\n";
            echo '<meta name="twitter:title" content="' . esc_attr($title) . '">' . "\n";
            if ($desc) echo '<meta name="twitter:description" content="' . esc_attr($desc) . '">' . "\n";
            if ($img) echo '<meta name="twitter:image" content="' . esc_url($img) . '">' . "\n";
        }
        echo "<!-- /BinaryPH AI SEO -->\n";
    }

    public static function output_homepage($url = '') {
        $desc = get_bloginfo('description');
        if (!$url) $url = home_url('/');
        echo "\n<!-- BinaryPH AI SEO -->\n";
        if ($desc) echo '<meta name="description" content="' . esc_attr($desc) . '">' . "\n";
        echo '<link rel="canonical" href="' . esc_url($url) . '">' . "\n";
        if (get_option('bps_og_tags_enabled', '1') === '1') {
            echo '<meta property="og:type" content="website">' . "\n";
            echo '<meta property="og:title" content="' . esc_attr(get_bloginfo('name')) . '">' . "\n";
            if ($desc) echo '<meta property="og:description" content="' . esc_attr($desc) . '">' . "\n";
            echo '<meta property="og:url" content="' . esc_url($url) . '">' . "\n";
        }
        echo "<!-- /BinaryPH AI SEO -->\n";
    }

    public static function filter_title($parts) {
        if (!self::active() || !is_singular()) return $parts;
        $post = get_queried_object();
        $a = BPS_Adapter_Factory::primary();
        $custom = $a->get_seo_title($post->ID);
        if ($custom) $parts['title'] = $custom;
        return $parts;
    }

    public static function pre_title($title) {
        if (!self::active() || !is_singular()) return $title;
        $post = get_queried_object();
        $a = BPS_Adapter_Factory::primary();
        $custom = $a->get_seo_title($post->ID);
        if ($custom) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- 'document_title_separator' is a WordPress core filter; we re-apply it so themes/plugins customising the separator continue to work for our SEO titles.
            $sep = apply_filters('document_title_separator', '-');
            return $custom . " $sep " . get_bloginfo('name');
        }
        return $title;
    }
}
