<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Installer {
    const DB_VERSION = '3.1.2';
    const DB_VERSION_OPTION = 'bps_db_version';

    public static function activate(): void {
        BPS_Capabilities::register();
        // Versioned upgrade blocks BEFORE anything stamps DB_VERSION: on the
        // deactivate → update files → reactivate path, activation is the first code
        // that runs on the new version (plugins_loaded fired before the plugin was
        // active), and the unconditional stamp below would otherwise skip the blocks
        // forever. maybe_upgrade() is a no-op when the stored version is current.
        self::maybe_upgrade();
        self::install_tables();
        self::migrate_legacy_options();
        // MUST run before seed_defaults_if_missing(): the preset default for bps_lb_ai
        // would otherwise satisfy the "option missing" check and silently skip the
        // legacy-chain conversion on deactivate/reactivate upgrades.
        self::maybe_migrate_lb_config();
        self::seed_defaults_if_missing();

        self::schedule_maintenance();

        if (get_option('bps_schedule_enabled', '0') === '1') {
            self::schedule_cron();
            // Install-and-forget warmup: first heuristic fills within ~10 minutes of
            // activation instead of waiting for the first 03:00 run. The delay gives the
            // user time to walk through the setup wizard first; whatever they configure
            // there is what resolve_features() reads when the run actually fires.
            if (!wp_next_scheduled('bps_optimize_first_run')) {
                wp_schedule_single_event(time() + 10 * MINUTE_IN_SECONDS, 'bps_optimize_first_run');
            }
        }

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
        set_transient('bps_setup_redirect', 1, 60);
        set_transient('bps_flush_rewrites', 1, MINUTE_IN_SECONDS);
    }

    public static function maybe_upgrade(): void {
        $current = get_option(self::DB_VERSION_OPTION, '0.0.0');
        if (version_compare($current, self::DB_VERSION, '<')) {
            // Right after an update every concurrent request lands here; only one may run
            // the dbDelta/DELETE work. add_option() is atomic (fails when the row exists).
            // A stale lock (crashed upgrade) is taken over after 5 minutes.
            $lock = (int) get_option('bps_upgrade_lock', 0);
            if ($lock && $lock > time() - 5 * MINUTE_IN_SECONDS) return;
            if ($lock) delete_option('bps_upgrade_lock');
            if (!add_option('bps_upgrade_lock', time(), '', false)) return;
            self::install_tables();
            self::migrate_legacy_options();
            // Order matters: the lb-config conversion must see bps_lb_ai still missing  - 
            // seed_defaults_if_missing() would fill it with the preset default first.
            self::maybe_migrate_lb_config();
            self::seed_defaults_if_missing();
            BPS_Crypto::migrate_plaintext_keys();

            // Earlier versions wrote bps_optimize_queue / bps_optimize_state with the default
            // autoload=yes; on shared hosting that bloats `alloptions` on every pageview. Force
            // delete here so the next BPS_Optimizer::start() recreates them with autoload=no.
            if (version_compare($current, '2.1.8', '<')) {
                delete_option('bps_optimize_queue');
                delete_option('bps_optimize_state');
            }

            // Heal known-broken numeric settings that earlier versions could leave at 0.
            // seed_defaults_if_missing() above only fills missing keys - it leaves an existing
            // option=0 alone. This pass forces a sane default when the stored value is unusable.
            if (version_compare($current, '2.2.1', '<')) {
                self::heal_numeric_setting('bps_max_api_calls_per_run', 1, 200, 10);
                self::heal_numeric_setting('bps_optimizer_click_max', 1, 2000, 50);
            }

            // v2.2.6 introduced `bps_opt_features` (per-feature mode map). Legacy users had
            // a single `bps_optimizer_ai_mode` that the cron used to read; without this
            // migration their AI cron would silently downgrade to heuristic.
            if (version_compare($current, '2.2.7', '<') && get_option('bps_opt_features', '__bps_unset') === '__bps_unset') {
                $legacy_mode = get_option('bps_optimizer_ai_mode', 'heuristic');
                if (!in_array($legacy_mode, ['heuristic', 'ai'], true)) $legacy_mode = 'heuristic';
                $features = ['focus_kw' => $legacy_mode, 'meta_desc' => $legacy_mode, 'seo_title' => $legacy_mode, 'image_alt' => $legacy_mode, 'orphans' => $legacy_mode];
                update_option('bps_opt_features', $features);
            }

            // v2.6.0 added match_type to bps_redirects. Pre-2.6 stored regex rules as
            // sources literally wrapped in `~...~`; the new lookup engine routes by
            // match_type column, so legacy regex rows must have their match_type backfilled
            // to 'regex' or they'd silently stop firing. Exact rows already default to
            // 'exact' via the column DEFAULT - no UPDATE needed for them.
            if (version_compare($current, '2.6.0', '<')) {
                global $wpdb;
                $rtable = $wpdb->prefix . 'bps_redirects';
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
                $wpdb->query("UPDATE $rtable SET match_type='regex' WHERE source LIKE '~%~' AND (match_type IS NULL OR match_type='exact')");
            }

            // v2.8.2 fixed three classes of poisoned state that pre-2.8.2 code left behind:
            // (1) needs-manual flags written during provider outages permanently excluded
            // fillable posts from automation - delete them so the next run retries everything
            // (genuinely unfillable posts get re-flagged, now with a 30-day retry TTL);
            // (2) cached Groq model lists mark qwen3 as vision-capable - drop all model
            // caches so refetches pick up the corrected mapping;
            // (3) the response cache holds JSON replies mangled to '{'/'json' by the
            // one-line cleaner - bump the cache version so they miss.
            if (version_compare($current, '2.8.2', '<')) {
                global $wpdb;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_bps_needs_manual', '_bps_fill_attempts')");
                if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
                    wp_cache_flush_group('post_meta');
                } else {
                    wp_cache_flush();
                }
                foreach (BPS_Providers::ids() as $pid) {
                    delete_transient('bps_models_' . $pid);
                    delete_transient('bps_models_unavailable_' . $pid);
                }
                update_option('bps_ai_cache_ver', (int) get_option('bps_ai_cache_ver', 1) + 1);
            }

            // v2.9.0: log pruning moved to its own daily event so it keeps running when
            // the automation schedule is off (the audit/AI-call/404 tables previously
            // grew unbounded in that state). Indexes on bps_audit.field/source come from
            // the install_tables() dbDelta above.
            if (version_compare($current, '2.9.0', '<')) {
                self::schedule_maintenance();
            }

            // v3.0.0: new routes (taxonomy sitemaps, /sitemap.xsl, trailing-slash tolerant
            // sitemap rules, safe category-base rules) need a rewrite flush, and the cached
            // sitemap index / llms.txt were built by the old generators.
            if (version_compare($current, '3.0.0', '<')) {
                set_transient('bps_flush_rewrites', 1, MINUTE_IN_SECONDS);
                delete_transient('bps_sitemap_index');
                delete_transient('bps_llms_txt');
                // Older defaults froze the sitemap URL into the robots.txt template at
                // install time; switch it to the live placeholder.
                $robots = get_option('bps_robots_txt', '');
                if (is_string($robots) && $robots !== '') {
                    update_option('bps_robots_txt', str_replace('Sitemap: ' . home_url('/sitemap.xml'), 'Sitemap: {sitemap}', $robots));
                }
            }

            update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
            delete_option('bps_upgrade_lock');
        }
    }

    /**
     * Forces a sane default when a stored numeric option is missing or out of range.
     * Used by maybe_upgrade() to repair invalid values written by earlier versions or by
     * users who saved an empty form field.
     * @param int $default
     * @param string $key
     * @param int $max
     * @param int $min
     */
    private static function heal_numeric_setting($key, $min, $max, $default): void {
        $current = get_option($key, '__bps_unset');
        if ($current === '__bps_unset') {
            update_option($key, $default);
            return;
        }
        $val = (int) $current;
        if ($val < $min || $val > $max) update_option($key, $default);
    }

    private static function install_tables(): void {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $audit = $wpdb->prefix . 'bps_audit';
        dbDelta("CREATE TABLE $audit (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            field VARCHAR(64) NOT NULL,
            old_value LONGTEXT NULL,
            new_value LONGTEXT NULL,
            source VARCHAR(32) NOT NULL DEFAULT 'manual',
            user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY post_id (post_id),
            KEY created_at (created_at),
            KEY field (field),
            KEY source (source)
        ) $charset;");

        $redirects = $wpdb->prefix . 'bps_redirects';
        // v2.6.0 added match_type / ignore_case / active / activate_at / deactivate_at to
        // bring us to feature parity with Rank Math's match-type / status / scheduling UX.
        // dbDelta detects the new columns from this CREATE TABLE statement and ALTERs the
        // live table in place. The UNIQUE KEY on source(191) constrains ALL rows, pattern
        // types included - intentional: the migrator's ON-DUPLICATE-KEY imports depend on
        // it, and two rules with an identical source would be ambiguous (only one fires).
        dbDelta("CREATE TABLE $redirects (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            source VARCHAR(255) NOT NULL,
            target VARCHAR(255) NOT NULL,
            match_type VARCHAR(16) NOT NULL DEFAULT 'exact',
            ignore_case TINYINT(1) NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1,
            activate_at DATETIME NULL,
            deactivate_at DATETIME NULL,
            code SMALLINT UNSIGNED NOT NULL DEFAULT 301,
            hits BIGINT UNSIGNED NOT NULL DEFAULT 0,
            last_hit DATETIME NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY source (source(191)),
            KEY match_type (match_type),
            KEY active (active)
        ) $charset;");

        $logs404 = $wpdb->prefix . 'bps_404s';
        dbDelta("CREATE TABLE $logs404 (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            url VARCHAR(255) NOT NULL,
            referrer VARCHAR(255) NULL,
            hits BIGINT UNSIGNED NOT NULL DEFAULT 1,
            last_hit DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY url (url(191))
        ) $charset;");

        $calls = $wpdb->prefix . 'bps_ai_calls';
        dbDelta("CREATE TABLE $calls (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            provider VARCHAR(32) NOT NULL,
            model VARCHAR(64) NOT NULL,
            prompt_tokens INT UNSIGNED NOT NULL DEFAULT 0,
            completion_tokens INT UNSIGNED NOT NULL DEFAULT 0,
            est_cost_cents DECIMAL(10,4) NOT NULL DEFAULT 0,
            success TINYINT(1) NOT NULL DEFAULT 1,
            error VARCHAR(191) NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY created_at (created_at)
        ) $charset;");
    }

    private static function migrate_legacy_options(): void {
        $map = [
            'binaryph_ai_seo_grok_api_key'         => 'bps_grok_api_key',
            'binaryph_ai_seo_gemini_api_key'       => 'bps_gemini_api_key',
            'binaryph_ai_seo_openrouter_api_key'   => 'bps_openrouter_api_key',
            'binaryph_ai_seo_ollama_api_key'       => 'bps_ollama_api_key',
            'binaryph_ai_seo_openwebui_api_key'    => 'bps_openwebui_api_key',
            'binaryph_ai_seo_pollinations_api_key' => 'bps_pollinations_api_key',
            'binaryph_ai_seo_openwebui_instance_url' => 'bps_openwebui_instance_url',
            'binaryph_ai_seo_default_ai'           => 'bps_default_ai',
            'binaryph_ai_seo_ai_model'             => 'bps_ai_model',
            'binaryph_ai_seo_schedule_enabled'     => 'bps_schedule_enabled',
            'binaryph_ai_seo_schedule_frequency'   => 'bps_schedule_frequency',
            'binaryph_ai_seo_schedule_time'        => 'bps_schedule_time',
            'binaryph_ai_seo_posts_last_synced'    => 'bps_posts_last_synced',
            'binaryph_ai_seo_pages_last_synced'    => 'bps_pages_last_synced',
            'binaryph_ai_seo_products_last_synced' => 'bps_products_last_synced',
        ];
        foreach ($map as $old => $new) {
            $val = get_option($old, null);
            if ($val !== null && get_option($new, null) === null) {
                update_option($new, $val);
            }
        }
    }

    /**
     * v2.8.0: the legacy "default AI + fallback chain" pair became the load-balancer
     * pool (bps_lb_ai). Convert once, only while bps_lb_ai has never been written:
     * legacy default first, chain order preserved, everything in it enabled, strategy
     * prefer-free-first. Free-first is a deliberate behavior change for upgraders (it
     * can demote an explicitly-chosen paid primary behind free providers) - it is the
     * product default for v2.8; users who want the old behavior pick "Fixed priority"
     * on the AI & Search tab. save_config() writes the legacy options back so old
     * readers stay truthful. Fresh installs (no legacy options either) skip this and
     * get the richer preset default from seed_defaults_if_missing() instead.
     */
    private static function maybe_migrate_lb_config(): void {
        if (!class_exists('BPS_AI_Router')) return;
        if (get_option('bps_lb_ai', '__bps_unset') !== '__bps_unset') return;
        // No legacy config at all = fresh install → let the preset default seed it.
        if (get_option('bps_default_ai', '__bps_unset') === '__bps_unset'
                && get_option('bps_fallback_chain', '__bps_unset') === '__bps_unset') {
            return;
        }
        $order = [];
        $default = (string) get_option('bps_default_ai', 'pollinations');
        if ($default !== '') $order[] = $default;
        foreach (explode(',', (string) get_option('bps_fallback_chain', 'pollinations,openrouter,gemini')) as $p) {
            $p = trim($p);
            if ($p !== '' && !in_array($p, $order, true)) $order[] = $p;
        }
        $providers = [];
        foreach ($order as $id) {
            $providers[] = ['id' => $id, 'enabled' => true, 'search' => 'off'];
        }
        BPS_AI_Router::save_config('free_first', $providers);

        // The legacy global custom model only ever applied to the primary provider  - 
        // carry it into that provider's per-provider model option.
        $legacy_model = (string) get_option('bps_ai_model', '');
        if ($legacy_model !== '' && $default !== '' && get_option("bps_{$default}_model", '') === '') {
            update_option("bps_{$default}_model", $legacy_model);
        }
    }

    private static function seed_defaults_if_missing(): void {
        $defaults = BPS_Presets::default_settings();
        foreach ($defaults as $k => $v) {
            if (get_option($k, '__bps_unset') === '__bps_unset') {
                add_option($k, $v);
            }
        }
    }

    /**
     * Self-heal: re-register the recurring event if it vanished (cron-manager plugins,
     * a restored database, a failed reschedule). Cheap - wp_next_scheduled() reads the
     * cron array that's already in alloptions. Hooked on admin_init so any wp-admin
     * visit repairs the schedule without the user touching settings.
     */
    public static function ensure_cron_scheduled(): void {
        // Maintenance (log pruning) is deliberately independent of the automation
        // toggle: 404 logging and audit writes continue while automation is off, and
        // pre-2.9.0 the pruners only ran from the automation run's tail - turning the
        // schedule off let three tables grow forever.
        self::schedule_maintenance();
        if (get_option('bps_schedule_enabled', '0') !== '1') return;
        if (!wp_next_scheduled('binaryph_ai_seo_cron_hook')) {
            self::schedule_cron();
        }
    }

    public static function schedule_maintenance(): void {
        if (!wp_next_scheduled('bps_maintenance_hook')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'bps_maintenance_hook');
        }
    }

    public static function schedule_cron(): void {
        if (wp_next_scheduled('binaryph_ai_seo_cron_hook')) return;
        $frequency = get_option('bps_schedule_frequency', 'daily');
        if ($frequency === 'daily') {
            $time_str = get_option('bps_schedule_time', '03:00');
            $next = self::next_daily_timestamp($time_str);
            wp_schedule_event($next, 'daily', 'binaryph_ai_seo_cron_hook');
        } else {
            wp_schedule_event(time(), $frequency, 'binaryph_ai_seo_cron_hook');
        }
    }

    /**
     * @param mixed $time_str
     */
    public static function next_daily_timestamp($time_str): int {
        // Compute the next occurrence of HH:MM in the SITE timezone and return a real UTC
        // epoch (what wp_schedule_event expects). The old implementation mixed WP's local
        // pseudo-timestamp with UTC mktime(), so "03:00" fired at 03:00 UTC on every
        // non-UTC site - hours off from what the settings screen promised.
        $parts = explode(':', (string) $time_str);
        $hour   = isset($parts[0]) ? max(0, min(23, (int) $parts[0])) : 3;
        $minute = isset($parts[1]) ? max(0, min(59, (int) $parts[1])) : 0;
        $now  = new DateTimeImmutable('now', wp_timezone());
        $next = $now->setTime($hour, $minute, 0);
        if ($next <= $now) $next = $next->modify('+1 day');
        return $next->getTimestamp();
    }
}
