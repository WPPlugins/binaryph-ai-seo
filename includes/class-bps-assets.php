<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Assets {
    public static function init() {
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin']);
        add_action('admin_body_class', [__CLASS__, 'body_class']);
    }

    public static function v($file) {
        $path = BINARYPH_AI_SEO_PATH . ltrim($file, '/');
        return file_exists($path) ? filemtime($path) : BINARYPH_AI_SEO_VERSION;
    }

    public static function enqueue_admin($hook) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $on_plugin_page = $screen && (strpos($screen->id, 'binaryph-seo') !== false || strpos($screen->id, 'binaryph-ai-seo') !== false);
        $on_post_edit  = in_array($hook, ['post.php', 'post-new.php'], true);

        if (!$on_plugin_page && !$on_post_edit) return;

        wp_enqueue_style('bps-tokens', BINARYPH_AI_SEO_URL . 'assets/css/tokens.css', [], self::v('assets/css/tokens.css'));
        wp_enqueue_style('bps-core', BINARYPH_AI_SEO_URL . 'assets/css/core.css', ['bps-tokens'], self::v('assets/css/core.css'));

        wp_enqueue_script('bps-core', BINARYPH_AI_SEO_URL . 'assets/js/core.js', ['wp-api-fetch'], self::v('assets/js/core.js'), true);
        wp_localize_script('bps-core', 'bpsCore', [
            'rest_url'  => esc_url_raw(rest_url('bps/v1/')),
            'nonce'     => wp_create_nonce('wp_rest'),
            'ajax_url'  => admin_url('admin-ajax.php'),
            'ajax_nonce'=> wp_create_nonce('binaryph_ai_seo_nonce'),
            'admin_url' => admin_url(),
            'plugin_url'=> BINARYPH_AI_SEO_URL,
            'has_provider' => function_exists('bps_has_any_provider_configured') ? bps_has_any_provider_configured() : false,
            'click_max'    => max(1, (int) get_option('bps_optimizer_click_max', 50)),
            'sched_max'    => max(1, (int) get_option('bps_max_api_calls_per_run', 10)),
            'opt_mode'     => get_option('bps_optimizer_ai_mode', 'heuristic'),
            'opt_features' => class_exists('BPS_Optimizer') ? BPS_Optimizer::resolve_features() : [
                'focus_kw' => 'heuristic', 'meta_desc' => 'heuristic', 'seo_title' => 'heuristic',
                'image_alt' => 'heuristic', 'orphans' => 'off',
            ],
            'autolink'     => [
                'enabled' => get_option('bps_orphan_autolink_enabled', '0') === '1',
                'count'   => ((int) get_option('bps_orphan_autolink_count', 1) === 3) ? 3 : 1,
            ],
            'next_cron'    => wp_next_scheduled('binaryph_ai_seo_cron_hook') ?: 0,
            'schedule_time'=> get_option('bps_schedule_time', '03:00'),
            'providers_url'=> admin_url('admin.php?page=binaryph-seo-settings&tab=providers'),
            'i18n'      => [
                'generic_error' => __('Something went wrong. Please try again.', 'binaryph-ai-seo'),
                'saved'         => __('Saved', 'binaryph-ai-seo'),
                'generating'    => __('Generating…', 'binaryph-ai-seo'),
                'retry'         => __('Retry', 'binaryph-ai-seo'),
                'pause'         => __('Pause', 'binaryph-ai-seo'),
                'resume'        => __('Resume', 'binaryph-ai-seo'),
                'cancel'        => __('Cancel', 'binaryph-ai-seo'),
            ],
        ]);

        // Page-specific. Resolve by URL ?page= slug rather than $screen->id, because WordPress
        // derives the submenu screen-ID prefix from sanitize_title( $menu_title ) — renaming the
        // menu label silently breaks any page_map keyed on the old screen_id.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only asset routing.
        $page_slug = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $slug_map = [
            'binaryph-seo'           => 'dashboard',
            'binaryph-seo-content'   => 'content',
            'binaryph-seo-redirects' => 'redirects',
            'binaryph-seo-schema'    => 'schema',
            'binaryph-seo-sitemap'   => 'sitemap',
            'binaryph-seo-audit'     => 'audit',
            'binaryph-seo-tools'     => 'tools',
            'binaryph-seo-settings'  => 'settings',
            'binaryph-seo-setup'     => 'wizard',
            'binaryph-seo-media'     => 'media',
        ];
        $page = $slug_map[$page_slug] ?? null;
        if ($page) {
            $css = "assets/css/pages/{$page}.css";
            $js  = "assets/js/pages/{$page}.js";
            if (file_exists(BINARYPH_AI_SEO_PATH . $css)) {
                wp_enqueue_style("bps-{$page}", BINARYPH_AI_SEO_URL . $css, ['bps-core'], self::v($css));
            }
            if (file_exists(BINARYPH_AI_SEO_PATH . $js)) {
                wp_enqueue_script("bps-{$page}", BINARYPH_AI_SEO_URL . $js, ['bps-core'], self::v($js), true);
            }
        }

        if ($on_post_edit) {
            $css = 'assets/css/pages/metabox.css';
            $js  = 'assets/js/pages/metabox.js';
            // Same existence guard as the page assets above — the CSS file ships
            // only when the metabox needs styles beyond core.css; enqueueing it
            // blindly produced a 404 stylesheet request on every post edit.
            if (file_exists(BINARYPH_AI_SEO_PATH . $css)) {
                wp_enqueue_style('bps-metabox', BINARYPH_AI_SEO_URL . $css, ['bps-core'], self::v($css));
            }
            if (file_exists(BINARYPH_AI_SEO_PATH . $js)) {
                wp_enqueue_script('bps-metabox', BINARYPH_AI_SEO_URL . $js, ['bps-core'], self::v($js), true);
            }
        }
    }

    public static function body_class($classes) {
        $classes .= ' bps-admin';
        return $classes;
    }
}
