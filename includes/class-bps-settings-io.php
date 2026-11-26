<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Settings_IO {

    /**
     * Whitelist of options that can be exported/imported (no API keys - those are encrypted per-site).
     * @return array<mixed>
     */
    public static function exportable_keys(): array {
        return [
            // General
            'bps_org_name', 'bps_org_logo', 'bps_org_address', 'bps_org_phone', 'bps_org_type',
            'bps_sitemap_enabled', 'bps_schema_article_enabled', 'bps_schema_breadcrumb_enabled',
            'bps_schema_org_enabled', 'bps_og_tags_enabled',
            // AI provider preferences (NOT keys)
            'bps_default_ai', 'bps_ai_model', 'bps_fallback_chain', 'bps_monthly_budget_cents',
            'bps_openwebui_instance_url',
            // v2.8 load balancer + search (still no keys - brave/pse/provider keys are
            // encrypted per-site and excluded)
            'bps_lb_ai', 'bps_lb_search', 'bps_lb_cooldown_secs', 'bps_ai_call_delay',
            'bps_google_pse_cx', 'bps_mistral_search_agent_id',
            'bps_groq_model', 'bps_gemini_model', 'bps_cerebras_model', 'bps_mistral_model',
            'bps_openrouter_model', 'bps_pollinations_model', 'bps_grok_model',
            'bps_ollama_model', 'bps_openwebui_model',
            // Automation
            'bps_schedule_enabled', 'bps_schedule_frequency', 'bps_schedule_time', 'bps_max_api_calls_per_run',
            'bps_catchup_enabled', 'bps_daily_ai_call_cap',
            'bps_optimizer_ai_mode', 'bps_optimizer_click_max', 'bps_media_alt_ai_mode', 'bps_opt_features',
            // Advanced
            'bps_coexistence_mode', 'bps_seo_target', 'bps_robots_txt',
            'bps_audit_log_enabled', 'bps_audit_max_rows', 'bps_redirect_404_logging', 'bps_dry_run_mode',
            'bps_show_advanced_settings', 'bps_locale_aware_prompts',
            // Verifications
            'bps_verify_google', 'bps_verify_bing', 'bps_verify_yandex', 'bps_verify_pinterest',
            'bps_verify_baidu', 'bps_verify_norton', 'bps_verify_alexa',
            // Tracking
            'bps_ga4_id', 'bps_ga4_exclude_admins', 'bps_ga4_anon_ip',
            // Links / archives
            'bps_external_nofollow', 'bps_external_newtab', 'bps_redirect_attachments',
            'bps_capitalize_titles', 'bps_strip_category_base',
            'bps_noindex_author', 'bps_noindex_date', 'bps_noindex_search', 'bps_noindex_paged',
            'bps_noindex_taxonomies',
            // Schema toggles
            'bps_schema_faq_enabled', 'bps_schema_howto_enabled', 'bps_schema_product_enabled',
            'bps_schema_recipe_enabled', 'bps_schema_event_enabled', 'bps_schema_course_enabled',
            'bps_schema_jobposting_enabled', 'bps_schema_localbusiness_locations',
            // llms.txt + AI visibility
            'bps_llms_txt_enabled', 'bps_llms_txt_intro', 'bps_markdown_enabled', 'bps_ai_crawler_policy',
            'bps_indexnow_enabled', 'bps_faq_display',
            // Social
            'bps_social_profiles', 'bps_default_og_image',
            // Orphan auto-link
            'bps_orphan_autolink_enabled', 'bps_orphan_autolink_count',
            // 404 noise filter
            'bps_404_filter_noise',
        ];
    }

    /**
     * @return array<mixed>
     */
    public static function export_array(): array {
        $data = ['plugin' => 'binaryph-ai-seo', 'version' => BINARYPH_AI_SEO_VERSION, 'exported_at' => current_time('mysql'), 'options' => []];
        foreach (self::exportable_keys() as $k) {
            // Use a sentinel so we can distinguish "option doesn't exist" from "exists but empty".
            // Earlier versions excluded '' which broke round-trip identity (importing a config
            // that intentionally cleared a field would leave the old value in place).
            $v = get_option($k, '__bps_unset');
            if ($v === '__bps_unset') continue;
            $data['options'][$k] = $v;
        }
        return $data;
    }

    /**
     * @return bool|string
     */
    public static function export_json() {
        return wp_json_encode(self::export_array(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param string $json
     * @return array<mixed>
     */
    public static function import_json($json): array {
        $data = json_decode($json, true);
        if (!is_array($data) || empty($data['options']) || !is_array($data['options'])) {
            return ['ok' => false, 'imported' => 0, 'error' => 'Invalid file'];
        }
        $allowed = array_flip(self::exportable_keys());
        $imported = 0;
        $schedule_touched = false;
        $routing_touched = false;
        foreach ($data['options'] as $k => $v) {
            if (!isset($allowed[$k])) continue;
            $clean = self::sanitize_imported_value($k, $v);
            if ($clean === null) continue; // type mismatch - skip rather than corrupt the option
            update_option($k, $clean);
            $imported++;
            if (in_array($k, ['bps_schedule_enabled', 'bps_schedule_frequency', 'bps_schedule_time'], true)) {
                $schedule_touched = true;
            }
            if ($k === 'bps_lb_ai' || $k === 'bps_lb_search' || substr($k, -6) === '_model') {
                $routing_touched = true;
            }
        }
        // Routing/search config changes what a prompt returns - bust the AI response
        // cache exactly like the settings tab does (via BPS_AI_Router::save_config).
        if ($routing_touched) {
            update_option('bps_ai_cache_ver', (int) get_option('bps_ai_cache_ver', 1) + 1);
        }
        // Imported schedule settings must actually take effect - the recurring event keeps
        // its registered interval/time until cleared and re-registered.
        if ($schedule_touched) {
            wp_clear_scheduled_hook('binaryph_ai_seo_cron_hook');
            if (get_option('bps_schedule_enabled', '0') === '1') {
                BPS_Installer::schedule_cron();
            }
        }
        // Same side effects the Automation-tab save performs: a queued catch-up one-shot
        // must die when the imported config turns either toggle off (else the dashboard
        // shows a misleading "catch-up active" line), and imported automation settings
        // change the throughput forecast.
        if (get_option('bps_schedule_enabled', '0') !== '1' || get_option('bps_catchup_enabled', '1') !== '1') {
            wp_clear_scheduled_hook('bps_optimize_catchup');
        }
        delete_transient('bps_backlog_forecast');
        return ['ok' => true, 'imported' => $imported];
    }

    /**
     * Coerce/sanitize an imported value to the type the rest of the plugin expects for that key.
     * Returns null if the value can't be made safe - caller skips that option rather than writing
     * a malformed type that would break feature toggles or admin UI.
     * @param (int|string) $key
     * @param mixed $value
     * @return array<string, int|list<array<string, bool|string>>|string>|list<string>|int|string|null
     */
    private static function sanitize_imported_value($key, $value) {
        // Boolean-style toggles stored as '1' or '0' strings.
        $bool_keys = [
            'bps_sitemap_enabled', 'bps_schema_article_enabled', 'bps_schema_breadcrumb_enabled',
            'bps_schema_org_enabled', 'bps_schema_faq_enabled', 'bps_schema_howto_enabled',
            'bps_schema_product_enabled', 'bps_schema_recipe_enabled', 'bps_schema_event_enabled',
            'bps_schema_course_enabled', 'bps_schema_jobposting_enabled',
            'bps_og_tags_enabled', 'bps_schedule_enabled', 'bps_audit_log_enabled',
            'bps_redirect_404_logging', 'bps_dry_run_mode', 'bps_show_advanced_settings',
            'bps_locale_aware_prompts', 'bps_ga4_exclude_admins', 'bps_ga4_anon_ip',
            'bps_external_nofollow', 'bps_external_newtab', 'bps_redirect_attachments',
            'bps_capitalize_titles', 'bps_strip_category_base',
            'bps_noindex_author', 'bps_noindex_date', 'bps_noindex_search', 'bps_noindex_paged',
            'bps_llms_txt_enabled',
        ];
        $bool_keys[] = 'bps_orphan_autolink_enabled';
        $bool_keys[] = 'bps_404_filter_noise';
        $bool_keys[] = 'bps_catchup_enabled';
        if (in_array($key, $bool_keys, true)) {
            if (is_bool($value) || is_int($value) || is_string($value)) {
                return ($value === '1' || $value === 1 || $value === true || $value === 'true') ? '1' : '0';
            }
            return null;
        }

        // Integer settings, clamped to the same bounds the Settings page's save_int()
        // enforces - an out-of-range import is harmful (a huge bps_ai_call_delay stalls
        // every cron run; an unbounded bps_max_api_calls_per_run lifts the AI spend cap).
        $int_keys = ['bps_max_api_calls_per_run', 'bps_monthly_budget_cents', 'bps_optimizer_click_max', 'bps_lb_cooldown_secs', 'bps_ai_call_delay', 'bps_daily_ai_call_cap', 'bps_audit_max_rows'];
        if (in_array($key, $int_keys, true)) {
            if (!is_numeric($value)) return null;
            $v = (int) $value;
            if ($key === 'bps_max_api_calls_per_run') return max(1, min(200, $v));
            if ($key === 'bps_optimizer_click_max') return max(1, min(2000, $v));
            if ($key === 'bps_monthly_budget_cents') return max(0, $v);
            if ($key === 'bps_ai_call_delay') return max(0, min(30, $v));
            if ($key === 'bps_lb_cooldown_secs') return max(30, min(3600, $v));
            if ($key === 'bps_daily_ai_call_cap') return max(1, min(1000, $v));
            return max(0, min(1000000, $v)); // bps_audit_max_rows, the last key in $int_keys
        }

        // v2.8 load-balancer configs: run through the same normalizers the router and
        // search layer use at read time, so a hand-edited import can't smuggle in
        // unknown providers/engines or invalid strategies.
        if ($key === 'bps_lb_ai') {
            if (!is_array($value) || !class_exists('BPS_AI_Router')) return null;
            $strategy = is_string($value['strategy'] ?? null) ? $value['strategy'] : 'free_first';
            if (!in_array($strategy, ['free_first', 'round_robin', 'priority'], true)) $strategy = 'free_first';
            $rows = [];
            foreach ((array) ($value['providers'] ?? []) as $row) {
                if (!is_array($row)) continue;
                $id = sanitize_key($row['id'] ?? '');
                if ($id === '' || !class_exists('BPS_Providers') || !BPS_Providers::get($id)) continue;
                $search = in_array($row['search'] ?? '', ['off', 'native', 'external'], true) ? $row['search'] : 'off';
                $rows[] = ['id' => $id, 'enabled' => !empty($row['enabled']), 'search' => $search];
            }
            return ['strategy' => $strategy, 'providers' => $rows];
        }
        if ($key === 'bps_lb_search') {
            if (!is_array($value) || !class_exists('BPS_Search')) return null;
            $strategy = in_array($value['strategy'] ?? '', ['priority', 'round_robin'], true) ? $value['strategy'] : 'priority';
            $rows = [];
            foreach ((array) ($value['engines'] ?? []) as $row) {
                if (!is_array($row)) continue;
                $id = sanitize_key($row['id'] ?? '');
                if (!in_array($id, BPS_Search::ENGINES, true)) continue;
                $rows[] = ['id' => $id, 'enabled' => !empty($row['enabled'])];
            }
            return [
                'strategy' => $strategy,
                'engines'  => $rows,
                'results'  => max(1, min(10, (int) ($value['results'] ?? 5))),
            ];
        }
        // Taxonomies kept out of search: a list of taxonomy names. Names this site does not have
        // are kept (the plugin that registers them may be activated later) but only as plain keys.
        if ($key === 'bps_noindex_taxonomies') {
            if (!is_array($value)) return null;
            $names = [];
            foreach ($value as $name) {
                if (!is_string($name)) continue;
                $name = sanitize_key($name);
                if ($name !== '') $names[] = $name;
            }
            return array_values(array_unique($names));
        }
        // Constrained integer (only 1 or 3 are valid for autolink count).
        if ($key === 'bps_orphan_autolink_count') {
            if (!is_numeric($value)) return null;
            $v = (int) $value;
            return in_array($v, [1, 3], true) ? $v : 1;
        }

        // Per-feature mode map (added v2.2.6). Validates each feature key against the
        // optimizer's known feature list and clamps to one of heuristic|ai|off.
        if ($key === 'bps_opt_features') {
            if (!is_array($value)) return null;
            $valid = ['heuristic', 'ai', 'off'];
            // Use the optimizer's own feature list as the source of truth (includes seo_title)
            // and default a missing/invalid feature to the same per-feature default
            // resolve_features() uses - 'off' for orphans, 'heuristic' otherwise - so importing
            // a config can't silently re-enable orphan auto-linking or drop seo_title.
            $feats = class_exists('BPS_Optimizer') ? BPS_Optimizer::FEATURES : ['focus_kw','meta_desc','seo_title','image_alt','orphans'];
            $out = [];
            foreach ($feats as $f) {
                $default = ($f === 'orphans') ? 'off' : 'heuristic';
                $v = isset($value[$f]) && is_string($value[$f]) ? $value[$f] : $default;
                $out[$f] = in_array($v, $valid, true) ? $v : $default;
            }
            return $out;
        }
        if ($key === 'bps_optimizer_ai_mode' || $key === 'bps_media_alt_ai_mode') {
            if (!is_string($value)) return null;
            return in_array($value, ['heuristic', 'ai'], true) ? $value : 'heuristic';
        }

        // URL-style strings.
        $url_keys = ['bps_org_logo', 'bps_openwebui_instance_url', 'bps_default_og_image'];
        if (in_array($key, $url_keys, true)) {
            return is_string($value) ? esc_url_raw($value) : null;
        }

        // Free-form text fields where multi-line is allowed.
        $textarea_keys = ['bps_robots_txt', 'bps_org_address', 'bps_llms_txt_intro', 'bps_schema_localbusiness_locations', 'bps_social_profiles'];
        if (in_array($key, $textarea_keys, true)) {
            return is_string($value) ? sanitize_textarea_field($value) : null;
        }

        // Enumerated keys (slugs/identifiers).
        $key_keys = ['bps_default_ai', 'bps_coexistence_mode', 'bps_seo_target', 'bps_schedule_frequency'];
        // Schema @type - case-sensitive, so sanitize_key() (which lowercases) would break it.
        if ($key === 'bps_org_type') {
            return in_array($value, ['Organization', 'LocalBusiness', 'Person', 'Restaurant', 'Store'], true) ? $value : null;
        }
        if ($key === 'bps_ai_crawler_policy') {
            return in_array($value, BPS_Robots::POLICIES, true) ? $value : null;
        }
        if (in_array($key, $key_keys, true)) {
            return is_string($value) ? sanitize_key($value) : null;
        }

        // Default: short string - covers org name, verification codes, GA4 ID, schedule time, fallback chain, ai_model.
        if (is_string($value) || is_numeric($value)) {
            return sanitize_text_field((string) $value);
        }
        return null;
    }
}
