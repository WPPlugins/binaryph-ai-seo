<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Presets {

    /**
     * @return array<mixed>
     */
    public static function default_settings(): array {
        $third = BPS_Adapter_Factory::detected_third_party();
        $coexistence = $third ? 'defer' : 'native';

        return [
            // Core
            'bps_default_ai'                  => 'pollinations',
            'bps_ai_model'                    => '',
            'bps_fallback_chain'              => 'pollinations,openrouter,gemini',
            // AI load balancer (v2.8): free-tier providers enabled by default - pool()
            // filters out anything without a saved key, so this is aspirational until
            // the user adds credentials. Strategy prefers free-effective providers.
            'bps_lb_ai'                       => [
                'strategy'  => 'free_first',
                'providers' => [
                    ['id' => 'groq',         'enabled' => true,  'search' => 'off'],
                    ['id' => 'gemini',       'enabled' => true,  'search' => 'off'],
                    ['id' => 'cerebras',     'enabled' => true,  'search' => 'off'],
                    ['id' => 'mistral',      'enabled' => true,  'search' => 'off'],
                    ['id' => 'openrouter',   'enabled' => true,  'search' => 'off'],
                    ['id' => 'pollinations', 'enabled' => true,  'search' => 'off'],
                    ['id' => 'grok',         'enabled' => false, 'search' => 'off'],
                    ['id' => 'ollama',       'enabled' => false, 'search' => 'off'],
                    ['id' => 'openwebui',    'enabled' => false, 'search' => 'off'],
                ],
            ],
            // Search-engine pool (v2.8): everything off until keys exist.
            'bps_lb_search'                   => [
                'strategy' => 'priority',
                'engines'  => [
                    ['id' => 'brave',         'enabled' => false],
                    ['id' => 'google_pse',    'enabled' => false],
                    ['id' => 'mistral_agent', 'enabled' => false],
                ],
                'results'  => 5,
            ],
            'bps_lb_cooldown_secs'            => 300,
            'bps_ai_call_delay'               => 2,
            'bps_ai_cache_ver'                => 1,
            'bps_coexistence_mode'            => $coexistence,
            'bps_seo_target'                  => 'auto',
            'bps_schedule_enabled'            => '1',
            'bps_schedule_frequency'          => 'daily',
            'bps_schedule_time'               => '03:00',
            'bps_max_api_calls_per_run'       => 10,
            'bps_catchup_enabled'             => '1',
            'bps_daily_ai_call_cap'           => 50,
            'bps_audit_max_rows'              => 5000,
            'bps_monthly_budget_cents'        => 0,
            'bps_optimizer_ai_mode'           => 'heuristic',
            'bps_optimizer_click_max'         => 50,
            'bps_media_alt_ai_mode'           => 'heuristic',
            // Per-feature mode map. 'heuristic' = run inline now, 'ai' = queue for the daily cron,
            // 'off' = skip. Default: every feature heuristic so a fresh install never burns tokens.
            'bps_opt_features'                => [
                'focus_kw'  => 'heuristic',
                'meta_desc' => 'heuristic',
                'seo_title' => 'heuristic',
                'image_alt' => 'heuristic',
                'orphans'   => 'heuristic',
            ],
            // Auto-link mode for orphan fixes - when on, the optimizer's orphan pass writes
            // a reverse meta on the top-N source posts and the front-end appends a small
            // "Related:" block with anchor links to the orphans. Off by default since some
            // users will object to auto-rendered output even when no DB write happens.
            'bps_orphan_autolink_enabled'     => '0',
            'bps_orphan_autolink_count'       => 1,
            // Filter bot-scan / attack-probe noise from the 404 log so it doesn't pollute
            // the "Low 404 rate" score component with traffic the user can't act on.
            'bps_404_filter_noise'            => '1',

            // Sitemap + native output
            'bps_sitemap_enabled'             => '1',
            'bps_robots_txt'                  => self::default_robots_txt(),
            'bps_og_tags_enabled'             => '1',

            // Logging
            'bps_redirect_404_logging'        => '1',
            'bps_audit_log_enabled'           => '1',
            'bps_dry_run_mode'                => '0',
            'bps_show_advanced_settings'      => '0',
            'bps_locale_aware_prompts'        => '1',

            // Organisation
            'bps_org_name'                    => get_bloginfo('name'),
            'bps_org_logo'                    => '',
            'bps_org_type'                    => 'Organization',

            // ---- v2.1 Schema ---- (all on; only emit when per-post fields are filled)
            'bps_schema_article_enabled'      => '1',
            'bps_schema_breadcrumb_enabled'   => '1',
            'bps_schema_org_enabled'          => '1',
            'bps_schema_faq_enabled'          => '1',
            'bps_schema_howto_enabled'        => '0', // Google retired HowTo rich results (2023)
            'bps_schema_product_enabled'      => '1',
            'bps_schema_recipe_enabled'       => '1',
            'bps_schema_event_enabled'        => '1',
            'bps_schema_course_enabled'       => '0', // Course Info rich result retired (2025)
            'bps_schema_jobposting_enabled'   => '1',

            // ---- v2.1 llms.txt ----
            'bps_llms_txt_enabled'            => '1',
            'bps_llms_txt_intro'              => '',

            // ---- v3.0 AI visibility ----
            'bps_markdown_enabled'            => '1',     // /post.md copies for AI agents (noindexed)
            'bps_ai_crawler_policy'           => 'allow', // robots.txt stays open to AI bots unless the owner opts out
            'bps_indexnow_enabled'            => '0',     // external service - opt-in only
            'bps_faq_display'                 => '0',     // changes public post output - opt-in
            'bps_social_profiles'             => '',
            'bps_default_og_image'            => '',

            // ---- v2.1 Archive noindex (sensible defaults) ----
            'bps_noindex_author'              => '0',
            'bps_noindex_date'                => '1',
            'bps_noindex_search'              => '1',
            'bps_noindex_paged'               => '0',

            // ---- v2.1 Links / titles (modern SEO best-practice defaults) ----
            'bps_redirect_attachments'        => '1', // Yoast/RM both default this on now
            'bps_external_nofollow'           => '0', // opinionated - user opt-in
            'bps_external_newtab'             => '0', // opinionated - user opt-in
            'bps_capitalize_titles'           => '0', // opinionated - user opt-in
            'bps_strip_category_base'         => '0', // changes URLs - must be opt-in

            // ---- v2.1 Tracking (defaults safe; codes themselves require user input) ----
            'bps_ga4_exclude_admins'          => '1',
            'bps_ga4_anon_ip'                 => '1',
        ];
    }

    /**
     * Default value for a checkbox-typed option, used by the settings UI so the rendered
     * checked-state matches the runtime default. Without this, a fresh install (before
     * Quick Setup writes the option row) shows on-by-default features as unchecked, and
     * a no-op Save would silently disable them. Returns '0' for unknown keys (safe fallback).
     * @param mixed $key
     */
    public static function checkbox_default($key): string {
        $defaults = self::default_settings();
        $v = $defaults[$key] ?? '0';
        return $v === '1' ? '1' : '0';
    }

    public static function default_robots_txt(): string {
        // {sitemap} is resolved at request time (BPS_Robots), so the line follows site-URL
        // changes and whichever sitemap is actually active.
        return "User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n\nSitemap: {sitemap}";
    }

    /**
     * @return array<mixed>
     */
    public static function presets(): array {
        // Every option a preset writes MUST have a consumer - earlier versions shipped
        // bps_image_vision_enabled / bps_product_schema_augment / bps_digest_enabled here,
        // which nothing read, so the wizard promised features that didn't exist.
        return [
            'blog' => [
                'label' => __('Blog', 'binaryph-ai-seo'),
                'description' => __('Best for content sites: focused on articles and SEO basics.', 'binaryph-ai-seo'),
                'settings' => [
                    'bps_schedule_frequency' => 'daily',
                    'bps_schema_article_enabled' => '1',
                ],
            ],
            'woocommerce' => [
                'label' => __('WooCommerce store', 'binaryph-ai-seo'),
                'description' => __('Best for shops: daily automation, product schema, and image alt-text fills.', 'binaryph-ai-seo'),
                'settings' => [
                    'bps_schedule_frequency' => 'daily',
                    'bps_schema_article_enabled' => '1',
                    'bps_schema_product_enabled' => '1',
                ],
            ],
            'news' => [
                'label' => __('News site', 'binaryph-ai-seo'),
                'description' => __('Best for high-frequency publishing: hourly automation.', 'binaryph-ai-seo'),
                'settings' => [
                    'bps_schedule_frequency' => 'hourly',
                    'bps_schema_article_enabled' => '1',
                ],
            ],
        ];
    }

    /**
     * @param bool $force_reset
     */
    public static function apply_quick_setup($force_reset = false): void {
        $defaults = self::default_settings();
        // First-time application replaces every default. Subsequent runs only fill genuinely-missing
        // keys (e.g. options newly added in a future plugin version) so we never silently overwrite
        // a customisation a user has already saved. Pass $force_reset = true for an explicit "reset
        // to defaults" action.
        $first_run = get_option('bps_quick_setup_complete', '0') !== '1';
        foreach ($defaults as $k => $v) {
            if ($first_run || $force_reset || get_option($k, '__bps_unset') === '__bps_unset') {
                update_option($k, $v);
            }
        }
        // Reset means "back to factory": also forget the preset badge, or the wizard keeps
        // marking the old profile as 'current' after everything it set was wiped.
        if ($force_reset) delete_option('bps_active_preset');

        // The wizard applies a preset FIRST, then chains quick-setup - whose first-run pass
        // rewrites every default and silently clobbered the preset the user just picked
        // (News → hourly reverted to daily). Re-apply the active preset's overrides last.
        $active = get_option('bps_active_preset', '');
        $presets = self::presets();
        if ($active !== '' && isset($presets[$active])) {
            foreach ($presets[$active]['settings'] as $k => $v) {
                update_option($k, $v);
            }
        }

        update_option('bps_quick_setup_complete', '1');
        update_option('bps_quick_setup_at', current_time('mysql'));
        self::reschedule_cron();
    }

    /**
     * @param string $preset_id
     */
    public static function apply_preset($preset_id): bool {
        $presets = self::presets();
        if (!isset($presets[$preset_id])) return false;
        foreach ($presets[$preset_id]['settings'] as $k => $v) {
            update_option($k, $v);
        }
        update_option('bps_active_preset', $preset_id);
        // Presets change bps_schedule_frequency - without a clear+reschedule the existing
        // recurring event keeps its old interval forever (News preset kept running daily).
        self::reschedule_cron();
        return true;
    }

    /**
     * Clear + re-register the recurring event so frequency/time changes actually take effect.
     */
    private static function reschedule_cron(): void {
        wp_clear_scheduled_hook('binaryph_ai_seo_cron_hook');
        if (get_option('bps_schedule_enabled', '0') === '1') {
            BPS_Installer::schedule_cron();
        }
    }
}
