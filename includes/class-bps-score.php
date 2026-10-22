<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Score {
    /**
     * @return void
     */
    public static function init() {}

    /**
     * Compute a 0-100 SEO health score from deterministic, cheap signals. Only measured
     * components count: a check with nothing to look at (no images, no posts long enough
     * to score) is "not measured" and leaves the denominator, instead of passing.
     */
    public static function compute(): int {
        $components = self::components();
        $total_weight = 0; $earned = 0;
        foreach ($components as $c) {
            if (!$c['measured']) continue;
            $total_weight += $c['weight'];
            $earned += $c['weight'] * ($c['ratio']);
        }
        if ($total_weight === 0) return 0;
        return (int) round(($earned / $total_weight) * 100);
    }

    /**
     * @return array<string, array{label: string, weight: int, ratio: float, measured: bool}>
     */
    public static function components(): array {
        $totals = self::content_totals();

        $kw_ratio   = self::ratio($totals['with_kw'], $totals['posts']);
        $desc_ratio = self::ratio($totals['with_desc'], $totals['posts']);
        $title_ratio = self::ratio($totals['with_title'], $totals['posts']);
        $alt_ratio  = self::ratio($totals['imgs_with_alt'], $totals['imgs']);
        $sitemap_ok = (get_option('bps_sitemap_enabled', '1') === '1') ? 1.0 : 0.0;
        // robots.txt is "configured" when search engines may crawl and it names a sitemap: the
        // default output does (we append the Sitemap line), so an empty custom field is fine.
        $robots_ok  = (get_option('blog_public') !== '0' && (trim((string) get_option('bps_robots_txt', '')) !== '' || $sitemap_ok === 1.0)) ? 1.0 : 0.0;
        $org_ok     = trim((string) get_option('bps_org_name', '')) !== '' ? 1.0 : 0.0;
        $err404_ratio = self::err404_health();
        $readability_ok = self::readability_ratio();

        $c = static fn(string $label, int $weight, ?float $ratio): array => ['label' => $label, 'weight' => $weight, 'ratio' => (float) ($ratio ?? 0.0), 'measured' => $ratio !== null];
        return [
            'focus_kw'      => $c(__('Focus keywords on posts', 'binaryph-ai-seo'), 20, $kw_ratio),
            'meta_desc'     => $c(__('Search snippets on posts', 'binaryph-ai-seo'), 20, $desc_ratio),
            'seo_title'     => $c(__('SEO titles on posts', 'binaryph-ai-seo'), 10, $title_ratio),
            'image_alt'     => $c(__('Alt text on images', 'binaryph-ai-seo'), 15, $alt_ratio),
            'sitemap'       => $c(__('Sitemap published', 'binaryph-ai-seo'), 10, $sitemap_ok),
            'robots'        => $c(__('robots.txt configured', 'binaryph-ai-seo'), 5, $robots_ok),
            'org_schema'    => $c(__('Organization info set', 'binaryph-ai-seo'), 5, $org_ok),
            'err404'        => $c(__('Low 404 rate', 'binaryph-ai-seo'), 10, $err404_ratio),
            'readability'   => $c(__('Readable content', 'binaryph-ai-seo'), 5, $readability_ok),
        ];
    }

    /**
     * Share of items done; null when there is nothing to measure.
     *
     * @param mixed $n
     * @param mixed $total
     */
    private static function ratio($n, $total): ?float {
        if ($total <= 0) return null;
        return (float) min(1.0, max(0.0, $n / $total));
    }

    /**
     * @return mixed
     */
    public static function content_totals() {
        $cached = get_transient('bps_content_totals');
        if ($cached !== false) return $cached;

        global $wpdb;
        $types = ['post', 'page'];
        if (class_exists('WooCommerce')) $types[] = 'product';
        // $in is built from a hard-coded $types whitelist via esc_sql; safe-by-construction.
        $in = "'" . implode("','", array_map('esc_sql', $types)) . "'";

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $posts = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status='publish' AND post_type IN ($in)");
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        $kw_keys = bps_meta_key_aliases('focus_kw');
        $desc_keys = bps_meta_key_aliases('meta_desc');
        $title_keys = bps_meta_key_aliases('seo_title');

        $with_kw   = self::count_with_meta($kw_keys, $types);
        $with_desc = self::count_with_meta($desc_keys, $types);
        $with_title = self::count_with_meta($title_keys, $types);

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $imgs = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment' AND post_mime_type LIKE 'image/%'");
        $imgs_with_alt = (int) $wpdb->get_var("SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type='attachment' AND p.post_mime_type LIKE 'image/%' AND pm.meta_key='_wp_attachment_image_alt' AND pm.meta_value <> ''");
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        $totals = compact('posts', 'with_kw', 'with_desc', 'with_title', 'imgs', 'imgs_with_alt');
        set_transient('bps_content_totals', $totals, 5 * MINUTE_IN_SECONDS);
        return $totals;
    }

    /**
     * Backlog vs throughput forecast for the dashboard/optimize flows. Answers the
     * question users actually ask ("automation runs every day - why is there always
     * work left?"): compares the AI-call backlog against the realistic daily budget
     * and the site's publishing pace.
     *
     * @return array{backlog_calls:int, budget_per_day:int, inflow_per_day:float,
     *               days:int|null, verdict:string, uncovered:int} verdict: clear|days|never|heuristic|off
     */
    public static function backlog_forecast(): array {
        $cached = get_transient('bps_backlog_forecast');
        if (is_array($cached)) return $cached;

        $features = class_exists('BPS_Optimizer') ? BPS_Optimizer::resolve_features() : [];
        $t = self::content_totals();
        $field_map = [
            'focus_kw'  => max(0, ($t['posts'] ?? 0) - ($t['with_kw'] ?? 0)),
            'meta_desc' => max(0, ($t['posts'] ?? 0) - ($t['with_desc'] ?? 0)),
            'seo_title' => max(0, ($t['posts'] ?? 0) - ($t['with_title'] ?? 0)),
            'image_alt' => max(0, ($t['imgs'] ?? 0) - ($t['imgs_with_alt'] ?? 0)),
        ];
        // Split by mode: only AI-mode fields consume the AI-call budget - heuristic
        // fields clear at up to 200/run with zero AI calls, and lumping them into the
        // AI math wildly overstated the ETA. Off-mode fields with missing items get
        // their own verdict so the dashboard can say WHY those counts are frozen.
        $backlog_ai = 0;
        $backlog_heur = 0;
        $backlog_uncovered = 0;
        $ai_post_features = 0;
        $ai_alt = false;
        foreach ($field_map as $f => $missing) {
            $mode = $features[$f] ?? 'off';
            if ($mode === 'off') {
                $backlog_uncovered += $missing;
                continue;
            }
            if ($mode === 'ai') {
                $backlog_ai += $missing;
                if ($f === 'image_alt') $ai_alt = true;
                else $ai_post_features++;
            } else {
                $backlog_heur += $missing;
            }
        }

        if ($backlog_ai === 0 && $backlog_heur === 0) {
            $verdict = $backlog_uncovered > 0 ? 'uncovered' : 'clear';
            $out = ['backlog_calls' => $backlog_uncovered, 'budget_per_day' => 0, 'inflow_per_day' => 0.0, 'days' => 0, 'verdict' => $verdict, 'uncovered' => $backlog_uncovered];
            set_transient('bps_backlog_forecast', $out, 5 * MINUTE_IN_SECONDS);
            return $out;
        }
        // Schedule-off check BEFORE the heuristic-only branch: a heuristic backlog on a
        // disabled schedule will also never auto-fill, and hiding the warning there was
        // exactly the silent frozen-counts state this helper exists to explain.
        if (get_option('bps_schedule_enabled', '0') !== '1') {
            $out = ['backlog_calls' => $backlog_ai + $backlog_heur, 'budget_per_day' => 0, 'inflow_per_day' => 0.0, 'days' => null, 'verdict' => 'off', 'uncovered' => $backlog_uncovered];
            set_transient('bps_backlog_forecast', $out, 5 * MINUTE_IN_SECONDS);
            return $out;
        }
        if ($backlog_ai === 0) {
            // Only heuristic work left - capped at 200 items/run, effectively one run.
            $out = ['backlog_calls' => $backlog_heur, 'budget_per_day' => 200, 'inflow_per_day' => 0.0, 'days' => 1, 'verdict' => 'heuristic', 'uncovered' => $backlog_uncovered];
            set_transient('bps_backlog_forecast', $out, 5 * MINUTE_IN_SECONDS);
            return $out;
        }

        // Realistic per-run ceiling: the wall clock (100s × 65% post-loop share) binds
        // before a large call cap does - assume ~(delay + 3s latency) per call.
        $per_run = max(1, (int) get_option('bps_max_api_calls_per_run', 10));
        $delay = max(0, (int) get_option('bps_ai_call_delay', 2));
        $per_run = min($per_run, max(1, (int) floor(65 / ($delay + 3))));
        if (get_option('bps_catchup_enabled', '1') === '1') {
            $budget = (float) max($per_run, (int) apply_filters('bps_daily_ai_call_cap', (int) get_option('bps_daily_ai_call_cap', 50)));
        } else {
            // Float math - weekly at a small cap is ~1.4 calls/day, and the old integer
            // floor turned that into 0, forcing a false "never clears" verdict.
            $freq = get_option('bps_schedule_frequency', 'daily');
            $runs_per_day = $freq === 'hourly' ? 24.0 : ($freq === 'weekly' ? 1 / 7 : 1.0);
            $budget = $per_run * $runs_per_day;
        }

        // Publishing pace: AI fields added per day = recent posts/day × AI-mode post
        // features (+1 when featured-image alts are AI too - approximation, close
        // enough for an honest ETA). Heuristic-mode fields don't consume AI budget.
        global $wpdb;
        $since = gmdate('Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $recent = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status='publish' AND post_type IN ('post','page') AND post_date_gmt >= %s",
            $since
        ));
        $fields_per_post = $ai_post_features + ($ai_alt ? 1 : 0);
        $inflow = round($recent / 14 * $fields_per_post, 1);

        $net = $budget - $inflow;
        $budget_display = max(1, (int) round($budget)); // weekly sub-1/day budgets must not render "~0 calls/day"
        if ($net <= 0) {
            $out = ['backlog_calls' => $backlog_ai, 'budget_per_day' => $budget_display, 'inflow_per_day' => $inflow, 'days' => null, 'verdict' => 'never', 'uncovered' => $backlog_uncovered];
        } else {
            $out = ['backlog_calls' => $backlog_ai, 'budget_per_day' => $budget_display, 'inflow_per_day' => $inflow, 'days' => max(1, (int) ceil($backlog_ai / $net)), 'verdict' => 'days', 'uncovered' => $backlog_uncovered];
        }
        set_transient('bps_backlog_forecast', $out, 5 * MINUTE_IN_SECONDS);
        return $out;
    }

    /**
     * @param array<mixed> $keys
     * @param list<string> $types
     */
    private static function count_with_meta($keys, $types): int {
        global $wpdb;
        // Both $in_keys and $in_types are built from caller-controlled whitelists via esc_sql; safe-by-construction.
        $in_keys = "'" . implode("','", array_map('esc_sql', $keys)) . "'";
        $in_types = "'" . implode("','", array_map('esc_sql', $types)) . "'";
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $count = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID WHERE p.post_status='publish' AND p.post_type IN ($in_types) AND pm.meta_key IN ($in_keys) AND pm.meta_value <> ''"
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return $count;
    }

    private static function err404_health(): float {
        // Cached: compute() runs on every dashboard load and optimize poll, and this is a
        // table scan on sites with bot traffic. 5 minutes matches the totals transient.
        $cached = get_transient('bps_err404_ratio');
        if ($cached !== false) return (float) $cached;

        global $wpdb;
        $table = $wpdb->prefix . 'bps_404s';
        $redirects = $wpdb->prefix . 'bps_redirects';
        // Count only *unresolved* 404s - entries the user has already redirected (exact-source
        // match in bps_redirects) shouldn't keep counting against the score for 30 days.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $count = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM $table l
             WHERE l.last_hit >= DATE_SUB(NOW(), INTERVAL 30 DAY)
               AND NOT EXISTS (SELECT 1 FROM $redirects r WHERE r.source = l.url)"
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $ratio = 0.2;
        if ($count === 0) $ratio = 1.0;
        elseif ($count <= 5) $ratio = 0.9;
        elseif ($count <= 20) $ratio = 0.7;
        elseif ($count <= 50) $ratio = 0.5;
        set_transient('bps_err404_ratio', $ratio, 5 * MINUTE_IN_SECONDS);
        return $ratio;
    }

    /**
     * Real readability signal (was a hard-coded 1.0 placeholder): average Flesch reading
     * ease over the 20 most recent posts, mapped so Flesch >= 60 ("plain English") earns
     * full credit. Cached 6 hours; content edits bust it via bust_cache(). Null (not
     * measured) when no recent post is long enough to score.
     */
    private static function readability_ratio(): ?float {
        $cached = get_transient('bps_readability_ratio');
        if ($cached !== false) return $cached === 'none' ? null : (float) $cached;

        $ratio = null;
        if (class_exists('BPS_AI_Helpers')) {
            $posts = get_posts([
                'post_type'      => 'post',
                'post_status'    => 'publish',
                'posts_per_page' => 20,
                'orderby'        => 'date',
                'order'          => 'DESC',
            ]);
            $scores = [];
            foreach ($posts as $p) {
                $text = wp_strip_all_tags(strip_shortcodes((string) $p->post_content));
                if (str_word_count($text) < 50) continue; // too short to score meaningfully
                $scores[] = BPS_AI_Helpers::flesch_score($text);
            }
            if (!empty($scores)) {
                $avg = array_sum($scores) / count($scores);
                $ratio = max(0.0, min(1.0, $avg / 60));
            }
        }
        set_transient('bps_readability_ratio', $ratio ?? 'none', 6 * HOUR_IN_SECONDS);
        return $ratio;
    }

    public static function bust_cache(): void {
        delete_transient('bps_content_totals');
        delete_transient('bps_readability_ratio');
    }

    /**
     * Hook handler for added/updated/deleted post-meta. Busts the totals cache only when the
     * meta key is one of the SEO fields that feeds the dashboard counters - focus_kw / meta_desc /
     * seo_title aliases plus image alt. Earlier versions only listened to save_post, so bulk
     * media alt-fill and optimizer runs (which use update_post_meta directly) left the dashboard
     * showing stale numbers until the 5-minute transient expired.
     * @param int $meta_id
     * @param string $meta_key
     * @param int $object_id
     */
    public static function maybe_bust_cache_for_meta($meta_id, $object_id, $meta_key): void {
        if (in_array($meta_key, self::tracked_meta_keys(), true)) self::bust_cache();
    }

    /**
     * @return mixed
     */
    private static function tracked_meta_keys() {
        static $cached = null;
        if ($cached === null) {
            $keys = ['_wp_attachment_image_alt'];
            if (function_exists('bps_meta_key_aliases')) {
                foreach (['focus_kw', 'meta_desc', 'seo_title'] as $f) {
                    $keys = array_merge($keys, bps_meta_key_aliases($f));
                }
            }
            $cached = array_values(array_unique($keys));
        }
        return $cached;
    }
}

// Autosave/revision guard: editor keystrokes fire save_post constantly; each one used
// to wipe the 5-minute totals transient, forcing a full recount on the next dashboard load.
add_action('save_post', function ($post_id) {
    if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) return;
    BPS_Score::bust_cache();
});
add_action('deleted_post',       ['BPS_Score', 'bust_cache']);
add_action('added_post_meta',    ['BPS_Score', 'maybe_bust_cache_for_meta'], 10, 3);
add_action('updated_post_meta',  ['BPS_Score', 'maybe_bust_cache_for_meta'], 10, 3);
add_action('deleted_post_meta',  ['BPS_Score', 'maybe_bust_cache_for_meta'], 10, 3);
