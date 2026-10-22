<?php
if (!defined('ABSPATH')) exit;

/**
 * Imports SEO data from Rank Math / Yoast / AIOSEO into BinaryPH AI SEO's native storage.
 * Idempotent - re-running will overwrite our keys, never the source plugin's data.
 *
 * Every $wpdb call here targets either WP core tables (postmeta) or third-party custom
 * tables (rank_math_*, aioseo_*) and our own (bps_redirects, bps_404s). Table identifiers
 * are derived from $wpdb->prefix + a hard-coded suffix, so they are safe-by-construction
 * even though they appear interpolated. Custom tables have no core caching API.
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter

class BPS_Migrator {

    const SOURCES = ['rankmath', 'yoast', 'aioseo'];
    const CANCEL_TRANSIENT = 'bps_migrate_cancel';
    const STALE_NOTICE_DISMISSED = 'bps_stale_data_notice_dismissed';

    public static function init(): void {
        add_action('admin_notices', [__CLASS__, 'maybe_show_stale_data_notice']);
        add_action('admin_init', [__CLASS__, 'maybe_dismiss_stale_data_notice']);
    }

    /**
     * Surfaces a one-line nudge on plugin pages (and the WP dashboard) when:
     *   - the user is in Standalone coexistence mode, AND
     *   - some Rank Math / Yoast / AIOSEO postmeta still exists in the database, AND
     *   - the import for that source has never been run (no `bps_last_import` for it).
     *
     * Catches the common foot-gun: user switches to Standalone before running the importer,
     * loses their per-post SEO data on the front-end without realising they need to migrate
     * first. The notice is dismissible per-user.
     */
    public static function maybe_show_stale_data_notice(): void {
        if (!current_user_can('activate_plugins')) return;
        if (get_user_meta(get_current_user_id(), self::STALE_NOTICE_DISMISSED, true)) return;
        if (get_option('bps_coexistence_mode', 'native') !== 'native') return;

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $screen_id = $screen ? (string) $screen->id : '';
        $on_relevant_page = strpos($screen_id, 'binaryph-seo') !== false || $screen_id === 'dashboard';
        if (!$on_relevant_page) return;

        $cached = get_transient('bps_stale_data_status');
        if ($cached === false) {
            $cached = self::detect_stale_sources();
            set_transient('bps_stale_data_status', $cached, 30 * MINUTE_IN_SECONDS);
        }
        if (empty($cached)) return;

        $names = ['rankmath' => 'Rank Math', 'yoast' => 'Yoast SEO', 'aioseo' => 'All in One SEO'];
        $labels = array_map(function ($s) use ($names) { return $names[$s] ?? ucfirst($s); }, $cached);
        $tools_url = admin_url('admin.php?page=binaryph-seo-tools');
        $dismiss_url = wp_nonce_url(add_query_arg(['bps_dismiss_stale_notice' => 1]), 'bps_dismiss_stale_notice');

        // Not is-dismissible - WP's built-in × button removes the DOM but doesn't fire our
        // user_meta save, so users who clicked × kept seeing the notice on every page load.
        // The "Dismiss" link below writes user_meta and then redirects.
        echo '<div class="notice notice-info"><p>';
        echo '<strong>' . esc_html__('BinaryPH AI SEO:', 'binaryph-ai-seo') . '</strong> ';
        printf(
            /* translators: 1: comma-separated list of detected SEO plugin names; 2: link open; 3: link close */
            esc_html__('We detected unmigrated SEO data from %1$s. Open %2$sTools → Import%3$s to copy that data into BinaryPH so it actually shows on your site.', 'binaryph-ai-seo'),
            '<strong>' . esc_html(implode(', ', $labels)) . '</strong>',
            '<a href="' . esc_url($tools_url) . '">',
            '</a>'
        );
        echo ' <a href="' . esc_url($dismiss_url) . '" style="margin-left:8px">' . esc_html__('Dismiss', 'binaryph-ai-seo') . '</a>';
        echo '</p></div>';
    }

    public static function maybe_dismiss_stale_data_notice(): void {
        if (!isset($_GET['bps_dismiss_stale_notice'])) return;
        if (!isset($_GET['_wpnonce']) || !wp_verify_nonce(sanitize_key(wp_unslash($_GET['_wpnonce'])), 'bps_dismiss_stale_notice')) return;
        if (!current_user_can('activate_plugins')) return;
        update_user_meta(get_current_user_id(), self::STALE_NOTICE_DISMISSED, 1);
        wp_safe_redirect(remove_query_arg(['bps_dismiss_stale_notice', '_wpnonce']));
        exit;
    }

    /**
     * Returns a list of source slugs ('rankmath','yoast','aioseo') whose data exists in the DB
     * but for which our importer has not been run. Cached for 30 minutes via transient.
     * @return list<string>
     */
    private static function detect_stale_sources() {
        global $wpdb;
        $stale = [];
        $last = get_option('bps_last_import', []);
        $imported_source = is_array($last) ? ($last['source'] ?? '') : '';

        // Rank Math.
        if ($imported_source !== 'rankmath') {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rm_count = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' LIMIT 1",
                'rank_math_focus_keyword'
            ));
            if ($rm_count > 0) $stale[] = 'rankmath';
        }

        // Yoast.
        if ($imported_source !== 'yoast') {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $yo_count = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' LIMIT 1",
                '_yoast_wpseo_focuskw'
            ));
            if ($yo_count > 0) $stale[] = 'yoast';
        }

        // AIOSEO (custom table). Reuse the existing table_exists() helper - the prior
        // inline implementation cast `SHOW TABLES LIKE ...` to (int), which collapses any
        // non-digit-prefixed table name to 0 and would have skipped this branch entirely.
        if ($imported_source !== 'aioseo') {
            $table = $wpdb->prefix . 'aioseo_posts';
            if (self::table_exists($table)) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
                $ai_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE keyphrases <> '' OR description <> ''");
                if ($ai_count > 0) $stale[] = 'aioseo';
            }
        }

        return $stale;
    }

    /** Bust the cached status whenever an import completes. */
    public static function bust_stale_cache(): void {
        delete_transient('bps_stale_data_status');
    }

    public static function request_cancel(): void {
        set_transient(self::CANCEL_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS);
    }

    /**
     * @phpstan-impure Reads a transient that a cancel request sets from another request.
     */
    public static function is_cancelled(): bool {
        return (bool) get_transient(self::CANCEL_TRANSIENT);
    }

    public static function clear_cancel(): void {
        delete_transient(self::CANCEL_TRANSIENT);
    }

    /**
     * Per-source meta-key map. The "robots" key needs special handling per source.
     * @param mixed $source
     * @return array<string, string>
     */
    private static function meta_map($source) {
        $maps = [
            'rankmath' => [
                'rank_math_focus_keyword'  => '_bps_focus_kw',
                'rank_math_description'    => '_bps_meta_desc',
                'rank_math_title'          => '_bps_seo_title',
                'rank_math_canonical_url'  => '_bps_canonical',
                'rank_math_primary_category' => '_bps_primary_category',
            ],
            'yoast' => [
                '_yoast_wpseo_focuskw'           => '_bps_focus_kw',
                '_yoast_wpseo_metadesc'          => '_bps_meta_desc',
                '_yoast_wpseo_title'             => '_bps_seo_title',
                '_yoast_wpseo_canonical'         => '_bps_canonical',
                '_yoast_wpseo_primary_category'  => '_bps_primary_category',
            ],
            // AIOSEO stores in custom table, not postmeta - handled separately.
            'aioseo' => [],
        ];
        return $maps[$source] ?? [];
    }

    /**
     * Returns counts of migratable data for a source. Used for the preview UI.
     * @param string $source
     * @return array<string, mixed>|null
     */
    public static function scan($source) {
        if (!in_array($source, self::SOURCES, true)) return null;
        global $wpdb;

        $result = [
            'source'     => $source,
            'available'  => self::source_has_data($source),
            'posts_with_kw' => 0,
            'posts_with_desc' => 0,
            'posts_with_title' => 0,
            'posts_with_canonical' => 0,
            'posts_with_noindex' => 0,
            'posts_with_primary_cat' => 0,
            'redirects'  => 0,
            'logs_404'   => 0,
            'unsupported_redirects' => 0,
            'term_meta_present' => 0,
            'schema_customizations' => [],
        ];

        if ($source === 'aioseo') {
            $table = $wpdb->prefix . 'aioseo_posts';
            if (self::table_exists($table)) {
                // AIOSEO populates `keyphrases` with `{"focus":{"keyphrase":""}}` even when no
                // keyword was set, so a raw "non-empty JSON" count over-reports drastically.
                // Decode each row and only count real keyphrases.
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $kp_rows = $wpdb->get_col("SELECT keyphrases FROM $table WHERE keyphrases <> '' AND keyphrases IS NOT NULL");
                $kp_count = 0;
                foreach ($kp_rows as $kp) {
                    $obj = json_decode((string) $kp, true);
                    if (is_array($obj) && !empty($obj['focus']['keyphrase'])) $kp_count++;
                }
                $result['posts_with_kw']    = $kp_count;
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $result['posts_with_desc']  = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE description <> '' AND description IS NOT NULL");
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $result['posts_with_title'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE title <> '' AND title IS NOT NULL");
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $result['posts_with_canonical'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE canonical_url <> '' AND canonical_url IS NOT NULL");
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $result['posts_with_noindex']   = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE robots_noindex = 1");
            }
            $rt = $wpdb->prefix . 'aioseo_redirects';
            if (self::table_exists($rt)) {
                // Match the run-path filters: skip empty source/target and disabled rows so
                // preview matches what actually gets imported.
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $result['redirects'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM $rt WHERE source_url <> '' AND (target_url <> '' OR type IN (410, 451)) AND (enabled IS NULL OR enabled = 1)");
            }
        } else {
            foreach (self::meta_map($source) as $src => $dst) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $count = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''",
                    $src
                ));
                if ($dst === '_bps_focus_kw')          $result['posts_with_kw'] = $count;
                if ($dst === '_bps_meta_desc')         $result['posts_with_desc'] = $count;
                if ($dst === '_bps_seo_title')         $result['posts_with_title'] = $count;
                if ($dst === '_bps_canonical')         $result['posts_with_canonical'] = $count;
                if ($dst === '_bps_primary_category')  $result['posts_with_primary_cat'] = $count;
            }
            $result['posts_with_noindex'] = self::scan_noindex_count($source);
            $result['term_meta_present'] = self::scan_term_meta_count($source);
            $result['schema_customizations'] = self::scan_schema_customizations($source);

            if ($source === 'rankmath') {
                $rt = $wpdb->prefix . 'rank_math_redirections';
                if (self::table_exists($rt)) {
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    $rows = $wpdb->get_results("SELECT sources FROM $rt WHERE status = 'active'");
                    foreach ($rows as $r) {
                        $sources = self::unserialize_safe($r->sources);
                        if (!is_array($sources) || empty($sources)) continue;
                        // Per source, matching the run path (one imported row per exact source).
                        foreach ($sources as $src_entry) {
                            $cmp = is_array($src_entry) ? ($src_entry['comparison'] ?? 'exact') : 'exact';
                            if ($cmp === 'exact') $result['redirects']++;
                            else $result['unsupported_redirects']++;
                        }
                    }
                }
                $lt = $wpdb->prefix . 'rank_math_404_logs';
                if (self::table_exists($lt)) {
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    $result['logs_404'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM $lt");
                }
            }
        }

        return $result;
    }

    /**
     * @param string $source
     */
    private static function scan_noindex_count($source): int {
        global $wpdb;
        if ($source === 'yoast') {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            return (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s",
                '_yoast_wpseo_meta-robots-noindex', '1'
            ));
        }
        if ($source === 'rankmath') {
            // rank_math_robots is serialized; can't COUNT(*) easily - sample-based estimate is fine for preview.
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = $wpdb->get_col($wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' LIMIT 5000",
                'rank_math_robots'
            ));
            $n = 0;
            foreach ($rows as $v) {
                $arr = self::unserialize_safe($v);
                if (is_array($arr) && in_array('noindex', $arr, true)) $n++;
            }
            return $n;
        }
        return 0;
    }

    /**
     * Counts term-meta rows for the source's basic SEO fields. Used by scan() so the import
     * preview can show term-level SEO will be migrated.
     * @param string $source
     */
    private static function scan_term_meta_count($source): int {
        global $wpdb;
        if ($source === 'rankmath') {
            $list = ['rank_math_focus_keyword', 'rank_math_description', 'rank_math_title', 'rank_math_canonical_url'];
            return (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->termmeta} WHERE meta_key IN (" . implode(',', array_fill(0, count($list), '%s')) . ") AND meta_value <> ''",
                ...$list
            ));
        }
        if ($source === 'yoast') {
            // Yoast term SEO lives in option `wpseo_taxonomy_meta`, not termmeta.
            $blob = get_option('wpseo_taxonomy_meta', []);
            if (!is_array($blob)) return 0;
            $count = 0;
            $fields = ['wpseo_focuskw', 'wpseo_desc', 'wpseo_title', 'wpseo_canonical'];
            foreach ($blob as $tax => $terms) {
                if (!is_array($terms)) continue;
                foreach ($terms as $fieldset) {
                    if (!is_array($fieldset)) continue;
                    foreach ($fields as $f) {
                        if (!empty($fieldset[$f])) $count++;
                    }
                }
            }
            return $count;
        }
        return 0;
    }

    /**
     * Detects per-post schema customizations in the source plugin that are NOT covered by our
     * automatic Article schema fallback. The user is told in the import preview which schema
     * types they will need to re-enter manually after switching to Standalone - we deliberately
     * do not attempt to copy this data because the source's serialized field shapes vary across
     * versions and a bad mapping would corrupt rich snippets.
     *
     * Returns ['FAQ' => 12, 'HowTo' => 3, ...] - empty array if nothing detected.
     * @param string $source
     * @return array<string, int>
     */
    private static function scan_schema_customizations($source) {
        global $wpdb;
        $patterns = [];

        if ($source === 'rankmath') {
            $patterns = [
                'FAQ'        => ['rank_math_schema_FAQPage'],
                'HowTo'      => ['rank_math_schema_HowTo'],
                'Recipe'     => ['rank_math_schema_Recipe'],
                'Event'      => ['rank_math_schema_Event'],
                'Course'     => ['rank_math_schema_Course'],
                'JobPosting' => ['rank_math_schema_JobPosting'],
                'Product'    => ['rank_math_schema_Product'],
            ];
        } elseif ($source === 'yoast') {
            // Yoast's per-post schema customization keys (Article type override is the most common).
            $patterns = [
                'Article-type override' => ['_yoast_wpseo_schema_article_type'],
                'Page-type override'    => ['_yoast_wpseo_schema_page_type'],
            ];
        }
        // AIOSEO stores schema in the aioseo_posts table column `schema`; surfacing those isn't
        // a simple postmeta count, so we omit AIOSEO from this preview rather than risk a wrong number.

        if (empty($patterns)) return [];

        $out = [];
        foreach ($patterns as $label => $keys) {
            $total = 0;
            foreach ($keys as $key) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $total += (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''",
                    $key
                ));
            }
            if ($total > 0) $out[$label] = $total;
        }
        return $out;
    }

    /**
     * @param string $source
     * @return bool
     */
    public static function source_has_data($source) {
        global $wpdb;
        if ($source === 'aioseo') {
            return self::table_exists($wpdb->prefix . 'aioseo_posts');
        }
        $sample_key = $source === 'rankmath' ? 'rank_math_focus_keyword' : '_yoast_wpseo_focuskw';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1",
            $sample_key
        )) > 0;
    }

    /**
     * @param string $table
     */
    private static function table_exists($table): bool {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $found = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
        return $found === $table;
    }

    /**
     * @param mixed $raw
     * @return mixed
     */
    private static function unserialize_safe($raw) {
        if (!is_string($raw) || $raw === '') return null;
        // maybe_unserialize handles both serialized and plain strings safely.
        $out = maybe_unserialize($raw);
        return $out;
    }

    /**
     * Runs the migration. Optional `$dry_run` does not write anything.
     * Returns a summary array.
     * @param bool $dry_run
     * @param string $source
     * @return mixed
     */
    public static function run($source, $dry_run = false) {
        if (!in_array($source, self::SOURCES, true)) return null;

        // A fresh run wipes any stale cancel flag from a prior aborted run.
        self::clear_cancel();

        $summary = [
            'source'   => $source,
            'dry_run'  => (bool) $dry_run,
            'meta_copied' => 0,
            'noindex_copied' => 0,
            'redirects_copied' => 0,
            'redirects_skipped' => 0,
            'logs_404_copied' => 0,
            'term_meta_copied' => 0,
            'cancelled' => false,
            'errors'   => [],
        ];

        try {
            if ($source === 'aioseo') {
                self::run_aioseo($summary, $dry_run);
            } else {
                self::run_meta_keys($source, $summary, $dry_run);
                if (!self::is_cancelled()) self::run_noindex($source, $summary, $dry_run);
                if (!self::is_cancelled()) self::run_term_meta($source, $summary, $dry_run);
                if ($source === 'rankmath' && !self::is_cancelled()) {
                    self::run_rankmath_redirects($summary, $dry_run);
                }
                if ($source === 'rankmath' && !self::is_cancelled()) {
                    self::run_rankmath_404s($summary, $dry_run);
                }
            }
            if (self::is_cancelled()) {
                $summary['cancelled'] = true;
            }
        } catch (Throwable $e) {
            $summary['errors'][] = $e->getMessage();
        }

        self::clear_cancel();

        // Redirect imports write straight to the table (bypassing BPS_Redirects::add()),
        // so the front-end rule-count cache must be busted whenever rows landed. Done
        // HERE - after the try/catch - so a cancel-early-return or a mid-loop exception
        // that already committed rows still invalidates the cache.
        if (!$dry_run && !empty($summary['redirects_copied']) && class_exists('BPS_Redirects')) {
            BPS_Redirects::bust_rule_counts();
        }

        // Only persist `bps_last_import` for completed (or genuinely-attempted) runs. A
        // cancelled run that wrote zero data shouldn't silence the stale-data nudge  - 
        // earlier versions did, and the user lost the prompt to ever finish migrating.
        if (!$dry_run && empty($summary['cancelled'])) {
            update_option('bps_last_import', [
                'source'  => $source,
                'time'    => current_time('mysql'),
                'summary' => $summary,
            ]);
            // The stale-data admin notice keys off `bps_last_import.source` - refresh now so
            // the notice disappears immediately on the next admin page load.
            self::bust_stale_cache();
        }
        return $summary;
    }

    /**
     * @param mixed $dry_run
     * @param string $source
     * @param array<string, mixed> $summary
     */
    private static function run_meta_keys($source, &$summary, $dry_run): void {
        global $wpdb;
        $map = self::meta_map($source);
        foreach ($map as $src_key => $dst_key) {
            if (self::is_cancelled()) return;
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''",
                $src_key
            ));
            $i = 0;
            foreach ($rows as $row) {
                if (($i++ % 50) === 0 && self::is_cancelled()) return;
                if (!$dry_run) {
                    update_post_meta((int) $row->post_id, $dst_key, $row->meta_value);
                }
                $summary['meta_copied']++;
            }
        }
    }

    /**
     * @param mixed $dry_run
     * @param string $source
     * @param mixed $summary
     */
    private static function run_noindex($source, &$summary, $dry_run): void {
        global $wpdb;
        if ($source === 'yoast') {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s",
                '_yoast_wpseo_meta-robots-noindex', '1'
            ));
            $i = 0;
            foreach ($rows as $row) {
                if (($i++ % 50) === 0 && self::is_cancelled()) return;
                if (!$dry_run) update_post_meta((int) $row->post_id, '_bps_noindex', '1');
                $summary['noindex_copied']++;
            }
        } elseif ($source === 'rankmath') {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''",
                'rank_math_robots'
            ));
            $i = 0;
            foreach ($rows as $row) {
                if (($i++ % 50) === 0 && self::is_cancelled()) return;
                $arr = self::unserialize_safe($row->meta_value);
                if (is_array($arr) && in_array('noindex', $arr, true)) {
                    if (!$dry_run) update_post_meta((int) $row->post_id, '_bps_noindex', '1');
                    $summary['noindex_copied']++;
                }
            }
        }
    }

    /**
     * Migrate term-level SEO. Both Rank Math (>= v1.0.40) and Yoast use term meta with the same
     * shape as their post meta - single-value strings keyed on the same names - so we can iterate
     * `wp_termmeta` and copy verbatim into our `_bps_*` term meta keys.
     * @param mixed $dry_run
     * @param string $source
     * @param mixed $summary
     */
    private static function run_term_meta($source, &$summary, $dry_run): void {
        global $wpdb;

        // Rank Math stores per-term SEO in `wp_termmeta` with the rank_math_* keys.
        // Yoast historically stored it in the option `wpseo_taxonomy_meta` (a serialised
        // array keyed by taxonomy → term_id → field), NOT in termmeta. Iterating termmeta
        // for `wpseo_*` always returned 0 rows - every Yoast term-SEO field was silently
        // lost on import.
        if ($source === 'rankmath') {
            $term_map = [
                'rank_math_focus_keyword'  => '_bps_focus_kw',
                'rank_math_description'    => '_bps_meta_desc',
                'rank_math_title'          => '_bps_seo_title',
                'rank_math_canonical_url'  => '_bps_canonical',
            ];
            foreach ($term_map as $src_key => $dst_key) {
                if (self::is_cancelled()) return;
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT term_id, meta_value FROM {$wpdb->termmeta} WHERE meta_key = %s AND meta_value <> ''",
                    $src_key
                ));
                $i = 0;
                foreach ($rows as $row) {
                    if (($i++ % 50) === 0 && self::is_cancelled()) return;
                    if (!$dry_run) {
                        update_term_meta((int) $row->term_id, $dst_key, $row->meta_value);
                    }
                    $summary['term_meta_copied']++;
                }
            }

            // Rank Math robots array → noindex flag.
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT term_id, meta_value FROM {$wpdb->termmeta} WHERE meta_key = %s AND meta_value <> ''",
                'rank_math_robots'
            ));
            foreach ($rows as $row) {
                if (self::is_cancelled()) return;
                $arr = self::unserialize_safe($row->meta_value);
                if (is_array($arr) && in_array('noindex', $arr, true)) {
                    if (!$dry_run) update_term_meta((int) $row->term_id, '_bps_noindex', '1');
                    $summary['term_meta_copied']++;
                }
            }
            return;
        }

        if ($source === 'yoast') {
            // wpseo_taxonomy_meta is shape:
            //   [taxonomy => [term_id => ['wpseo_focuskw' => …, 'wpseo_desc' => …, 'wpseo_title' => …,
            //                              'wpseo_canonical' => …, 'wpseo_noindex' => 'noindex'|'index'|'default']]]
            $blob = get_option('wpseo_taxonomy_meta', []);
            if (!is_array($blob)) return;
            $field_map = [
                'wpseo_focuskw'   => '_bps_focus_kw',
                'wpseo_desc'      => '_bps_meta_desc',
                'wpseo_title'     => '_bps_seo_title',
                'wpseo_canonical' => '_bps_canonical',
            ];
            $i = 0;
            foreach ($blob as $tax => $terms) {
                if (!is_array($terms)) continue;
                foreach ($terms as $term_id => $fields) {
                    if (($i++ % 50) === 0 && self::is_cancelled()) return;
                    if (!is_array($fields)) continue;
                    $term_id = (int) $term_id;
                    if ($term_id <= 0) continue;
                    foreach ($field_map as $src_key => $dst_key) {
                        if (!empty($fields[$src_key])) {
                            if (!$dry_run) update_term_meta($term_id, $dst_key, (string) $fields[$src_key]);
                            $summary['term_meta_copied']++;
                        }
                    }
                    if (isset($fields['wpseo_noindex']) && $fields['wpseo_noindex'] === 'noindex') {
                        if (!$dry_run) update_term_meta($term_id, '_bps_noindex', '1');
                        $summary['term_meta_copied']++;
                    }
                }
            }
        }
    }

    /**
     * @param mixed $dry_run
     * @param mixed $summary
     */
    private static function run_rankmath_redirects(&$summary, $dry_run): void {
        global $wpdb;
        $rt = $wpdb->prefix . 'rank_math_redirections';
        if (!self::table_exists($rt)) return;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results("SELECT sources, url_to, header_code, hits FROM $rt WHERE status = 'active'");
        $dest = $wpdb->prefix . 'bps_redirects';
        $i = 0;
        foreach ($rows as $r) {
            if (($i++ % 50) === 0 && self::is_cancelled()) return;
            $sources = self::unserialize_safe($r->sources);
            if (!is_array($sources) || empty($sources)) { $summary['redirects_skipped']++; continue; }
            $target = (string) $r->url_to;
            $code = (int) $r->header_code ?: 301;
            // 410 Gone / 451 Unavailable emit a status and never redirect, so Rank Math
            // stores them with an empty url_to - that's a valid rule, not a broken one.
            $is_maintenance = in_array($code, [410, 451], true);

            // A Rank Math redirection can carry several sources sharing one target. Import
            // one row per supported (exact) source; each unsupported/empty one is skipped.
            foreach ($sources as $src_entry) {
                $cmp = is_array($src_entry) ? ($src_entry['comparison'] ?? 'exact') : 'exact';
                $pattern = is_array($src_entry) ? (string) ($src_entry['pattern'] ?? '') : '';
                if ($cmp !== 'exact' || $pattern === '') { $summary['redirects_skipped']++; continue; }

                $source = '/' . ltrim($pattern, '/');
                $source = rtrim($source, '/') . '/';
                // '/' = homepage rule (or an empty source normalized to '/'). This path
                // writes directly to the table, bypassing BPS_Redirects::add()'s
                // homepage-lockout guard - skip it here, and redirect rows with no target.
                if ($source === '/' || ($target === '' && !$is_maintenance)) { $summary['redirects_skipped']++; continue; }

                if (!$dry_run) {
                    // INSERT IGNORE-style: use INSERT ... ON DUPLICATE KEY UPDATE on the unique source key.
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    $wpdb->query($wpdb->prepare(
                        "INSERT INTO %i (source, target, code, hits, created_at)
                         VALUES (%s, %s, %d, %d, %s)
                         ON DUPLICATE KEY UPDATE target = VALUES(target), code = VALUES(code)",
                        $dest, $source, $target, $code, (int) $r->hits, current_time('mysql')
                    ));
                }
                $summary['redirects_copied']++;
            }
        }
    }

    /**
     * @param mixed $dry_run
     * @param mixed $summary
     */
    private static function run_rankmath_404s(&$summary, $dry_run): void {
        global $wpdb;
        $lt = $wpdb->prefix . 'rank_math_404_logs';
        if (!self::table_exists($lt)) return;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results("SELECT uri, accessed, times_accessed, referer FROM $lt");
        $dest = $wpdb->prefix . 'bps_404s';
        $i = 0;
        foreach ($rows as $r) {
            if (($i++ % 50) === 0 && self::is_cancelled()) return;
            $url = '/' . ltrim((string) $r->uri, '/');
            if (!$dry_run) {
                // Idempotent: re-running the import takes the LARGER of source-hits vs already-stored.
                // Earlier `hits = hits + VALUES(hits)` doubled counts on every re-run.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->query($wpdb->prepare(
                    "INSERT INTO %i (url, referrer, hits, last_hit)
                     VALUES (%s, %s, %d, %s)
                     ON DUPLICATE KEY UPDATE hits = GREATEST(hits, VALUES(hits)), last_hit = GREATEST(last_hit, VALUES(last_hit))",
                    $dest,
                    substr($url, 0, 255),
                    $r->referer ? substr((string) $r->referer, 0, 255) : null,
                    max(1, (int) $r->times_accessed),
                    $r->accessed ?: current_time('mysql')
                ));
            }
            $summary['logs_404_copied']++;
        }
    }

    /**
     * @param mixed $dry_run
     * @param array<string, mixed> $summary
     */
    private static function run_aioseo(&$summary, $dry_run): void {
        global $wpdb;
        $src = $wpdb->prefix . 'aioseo_posts';
        if (!self::table_exists($src)) return;

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results("SELECT post_id, title, description, canonical_url, keyphrases, robots_noindex FROM $src");
        $i = 0;
        foreach ($rows as $r) {
            if (($i++ % 50) === 0 && self::is_cancelled()) return;
            $post_id = (int) $r->post_id;
            if (!$post_id) continue;

            if (!empty($r->title)) {
                if (!$dry_run) update_post_meta($post_id, '_bps_seo_title', $r->title);
                $summary['meta_copied']++;
            }
            if (!empty($r->description)) {
                if (!$dry_run) update_post_meta($post_id, '_bps_meta_desc', $r->description);
                $summary['meta_copied']++;
            }
            if (!empty($r->canonical_url)) {
                if (!$dry_run) update_post_meta($post_id, '_bps_canonical', $r->canonical_url);
                $summary['meta_copied']++;
            }
            if (!empty($r->keyphrases)) {
                $kp = json_decode($r->keyphrases, true);
                $kw = $kp['focus']['keyphrase'] ?? '';
                if ($kw !== '') {
                    if (!$dry_run) update_post_meta($post_id, '_bps_focus_kw', $kw);
                    $summary['meta_copied']++;
                }
            }
            if ((int) $r->robots_noindex === 1) {
                if (!$dry_run) update_post_meta($post_id, '_bps_noindex', '1');
                $summary['noindex_copied']++;
            }
        }

        if (self::is_cancelled()) return;

        $rt = $wpdb->prefix . 'aioseo_redirects';
        if (self::table_exists($rt)) {
            // NULL `enabled` counts as enabled - keeps this in sync with the scan
            // preview query, which would otherwise over-report what gets imported.
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $redir = $wpdb->get_results("SELECT source_url, target_url, type, hits FROM $rt WHERE enabled IS NULL OR enabled = 1");
            $dest = $wpdb->prefix . 'bps_redirects';
            $j = 0;
            foreach ($redir as $r) {
                if (($j++ % 50) === 0 && self::is_cancelled()) return;
                $source = '/' . ltrim((string) $r->source_url, '/');
                $source = rtrim($source, '/') . '/';
                $target = (string) $r->target_url;
                $code = (int) $r->type ?: 301;
                // '/' = empty source_url normalized, or an explicit homepage rule  - 
                // this direct INSERT bypasses add()'s homepage-lockout guard. An empty
                // target is only valid for 410/451, which emit a status instead of redirecting.
                if ($source === '/' || ($target === '' && !in_array($code, [410, 451], true))) { $summary['redirects_skipped']++; continue; }
                if (!$dry_run) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    $wpdb->query($wpdb->prepare(
                        "INSERT INTO %i (source, target, code, hits, created_at)
                         VALUES (%s, %s, %d, %d, %s)
                         ON DUPLICATE KEY UPDATE target = VALUES(target), code = VALUES(code)",
                        $dest, $source, $target, $code, (int) ($r->hits ?: 0), current_time('mysql')
                    ));
                }
                $summary['redirects_copied']++;
            }
        }
    }
}
