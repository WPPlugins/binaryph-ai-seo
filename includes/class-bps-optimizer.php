<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * "Optimize Everything" - chunked, resumable, REST-driven.
 * The frontend calls /bps/v1/optimize/start to seed a queue, then polls /optimize/step.
 */
class BPS_Optimizer {
    const QUEUE_OPT = 'bps_optimize_queue';
    const STATE_OPT = 'bps_optimize_state';

    /**
     * @return void
     */
    public static function init() {}

    const FEATURES = ['focus_kw', 'meta_desc', 'seo_title', 'image_alt', 'orphans'];

    /**
     * Resolves the AI mode for an optimizer run. Per-run override takes priority over the
     * stored option. Defaults to 'heuristic' so a fresh install never burns provider credits
     * unless the user explicitly opts in.
     * @param mixed $override
     */
    public static function resolve_mode($override = null): string {
        $valid = ['heuristic', 'ai'];
        if (in_array($override, $valid, true)) return $override;
        $stored = get_option('bps_optimizer_ai_mode', 'heuristic');
        return in_array($stored, $valid, true) ? $stored : 'heuristic';
    }

    /**
     * Returns a normalised features map: every key in self::FEATURES present, every value
     * one of 'heuristic'|'ai'|'off'. Falls back to 'heuristic' for unknown values so a
     * mangled option can't make the optimizer skip everything.
     *
     * @param array<mixed> $override Per-call override (e.g. from REST request body).
     * @return array<string, string>
     */
    public static function resolve_features($override = null): array {
        $valid = ['heuristic', 'ai', 'off'];
        $stored = get_option('bps_opt_features', []);
        if (!is_array($stored)) $stored = [];
        if (!is_array($override)) $override = [];
        $out = [];
        foreach (self::FEATURES as $f) {
            $default = ($f === 'orphans') ? 'off' : 'heuristic';
            $candidate = $override[$f] ?? $stored[$f] ?? $default;
            if (!in_array($candidate, $valid, true)) $candidate = $default;
            $out[$f] = $candidate;
        }
        return $out;
    }

    /**
     * True if any feature is set to 'ai' - used to decide whether the run needs a provider
     * configured and whether to register the daily cron.
     * @param array<mixed> $features
     */
    public static function has_ai_feature(array $features): bool {
        foreach (self::FEATURES as $f) {
            if (($features[$f] ?? '') === 'ai') return true;
        }
        return false;
    }

    /**
     * Splits the features map into two: which features run inline now (heuristic) and
     * which need the cron (ai). 'off' is dropped on both sides.
     * @param array<string, string> $features
     * @return array<mixed>
     */
    public static function split_features(array $features): array {
        $now = []; $sched = [];
        foreach (self::FEATURES as $f) {
            $m = $features[$f] ?? 'heuristic';
            if ($m === 'heuristic') $now[] = $f;
            elseif ($m === 'ai')    $sched[] = $f;
        }
        return ['inline' => $now, 'scheduled' => $sched];
    }

    /**
     * Starts an inline run. Only HEURISTIC features end up in the queue here - AI features
     * are routed to the cron via schedule_features(). The legacy single-mode signature is
     * preserved so old JS still works; new callers should pass a features map.
     *
     * @param string $scope        'all' for now (reserved)
     * @param string|null $mode    Legacy. If 'ai' or 'heuristic', applied to every feature.
     * @param int|null $limit      Per-run hard cap.
     * @param array<mixed> $features Per-feature mode map. Wins over $mode.
     * @return mixed
     */
    public static function start($scope = 'all', $mode = null, $limit = null, $features = null) {
        // Translate legacy single-mode into a uniform features map when the caller didn't
        // pass features. Keeps existing tests + 3rd-party callers working.
        if (!is_array($features)) {
            $legacy_mode = self::resolve_mode($mode);
            $features = array_fill_keys(self::FEATURES, $legacy_mode);
        }
        $features = self::resolve_features($features);

        if (self::has_ai_feature($features) && !bps_has_any_provider_configured()) {
            return [
                'error' => 'no_provider',
                'message' => __('AI mode needs an API key. Add one in Settings → AI & Search, or run without AI to use heuristics.', 'binaryph-ai-seo'),
                'settings_url' => admin_url('admin.php?page=binaryph-seo-settings&tab=ai-search'),
            ];
        }

        // Persist the map so the cron + future inline runs read the same thing.
        update_option('bps_opt_features', $features);
        self::sync_legacy_mode($features);

        $split = self::split_features($features);
        // The inline queue only contains heuristic features (AI is cron-only - slow + tokens).
        $inline_features = array_fill_keys($split['inline'], 'heuristic');
        $capped = false;
        $queue = self::build_queue($inline_features, $limit, $capped);

        // Stored as autoload=no - these are only read during an active run, never on
        // front-end pageviews. Storing them autoload=yes (the update_option default)
        // would bloat alloptions with up to 500 post records on every request.
        delete_option(self::QUEUE_OPT);
        delete_option(self::STATE_OPT);
        add_option(self::QUEUE_OPT, $queue, '', false);
        add_option(self::STATE_OPT, [
            'started'      => current_time('mysql'),
            'capped'       => $capped, // queue hit the per-run cap; JS tells the user to run again
            'total'        => count($queue),
            'done'         => 0,
            'failed'       => 0,
            'paused'       => false,
            'cancelled'    => false,
            'mode'         => 'heuristic',                // inline runs are always heuristic now
            'features'     => $features,                  // full map for the dashboard summary
            'inline'       => $split['inline'],
            'scheduled'    => $split['scheduled'],
            'score_before' => BPS_Score::compute(),
        ], '', false);

        // If any feature is AI, register the daily cron and prime an immediate first run
        // (within ~60s) so the user sees progress without waiting until 03:00. The cron
        // itself reads `bps_opt_features` and processes only the AI-marked features.
        if (!empty($split['scheduled'])) {
            self::ensure_daily_cron();
            self::trigger_first_ai_run();
        }

        $status = self::status();
        // Feature modes changed - the cached forecast is stale, and the JS uses the
        // fresh one to tell the user how long the background AI work will take.
        delete_transient('bps_backlog_forecast');
        $status['forecast'] = BPS_Score::backlog_forecast();
        $status['catchup_enabled'] = get_option('bps_catchup_enabled', '1') === '1';
        return $status;
    }

    /**
     * Caller wants AI features queued without an inline run (e.g. user only ticked AI for
     * one feature and skipped the rest). Saves the map, ensures the cron is registered,
     * and pings an immediate first run.
     * @param array<string, string> $features
     * @return array<mixed>
     */
    public static function schedule_features(array $features): array {
        $features = self::resolve_features($features);
        if (self::has_ai_feature($features) && !bps_has_any_provider_configured()) {
            return [
                'error' => 'no_provider',
                'message' => __('AI mode needs an API key. Add one in Settings → AI & Search.', 'binaryph-ai-seo'),
                'settings_url' => admin_url('admin.php?page=binaryph-seo-settings&tab=ai-search'),
            ];
        }
        update_option('bps_opt_features', $features);
        self::sync_legacy_mode($features);

        $split = self::split_features($features);
        if (!empty($split['scheduled'])) {
            self::ensure_daily_cron();
            self::trigger_first_ai_run();
        }
        delete_transient('bps_backlog_forecast');
        return [
            'ok'        => true,
            'features'  => $features,
            'scheduled' => $split['scheduled'],
            'inline'    => $split['inline'],
            'next_run'  => wp_next_scheduled('binaryph_ai_seo_cron_hook'),
            'forecast'  => BPS_Score::backlog_forecast(),
            'catchup_enabled' => get_option('bps_catchup_enabled', '1') === '1',
        ];
    }

    /**
     * Keeps the legacy blanket mode (`bps_optimizer_ai_mode`) in step with the per-feature
     * map. The metabox and Content-page Generate buttons read the legacy option (via
     * bpsCore.opt_mode) - without this sync, flipping the dashboard AI toggle never made
     * per-post generation use AI.
     * @param array<string, string> $features
     */
    private static function sync_legacy_mode(array $features): void {
        update_option('bps_optimizer_ai_mode', self::has_ai_feature($features) ? 'ai' : 'heuristic');
    }

    /**
     * Ensures the recurring daily cron event is registered. Idempotent.
     */
    private static function ensure_daily_cron(): void {
        update_option('bps_schedule_enabled', '1');
        if (get_option('bps_schedule_frequency', 'daily') === '') {
            update_option('bps_schedule_frequency', 'daily');
        }
        if (!wp_next_scheduled('binaryph_ai_seo_cron_hook')) {
            BPS_Installer::schedule_cron();
        }
    }

    /**
     * Schedules a one-shot run for ~60 seconds from now so the user gets fast feedback when
     * they enable AI features. The handler is `bps_cron_first_run_handler` (which calls
     * `bps_run_automation`), so this is just an extra firing - not a parallel code path.
     *
     * Idempotent against rapid clicks: if a one-shot is already pending, do nothing.
     * Idempotent against in-flight runs: the cron lock (5-min) serialises overlapping work.
     */
    private static function trigger_first_ai_run(): void {
        if (wp_next_scheduled('bps_optimize_first_run')) return;
        wp_schedule_single_event(time() + 60, 'bps_optimize_first_run');
    }

    /**
     * @return mixed
     */
    public static function status() {
        $q = get_option(self::QUEUE_OPT, []);
        $s = get_option(self::STATE_OPT, []);
        $s['remaining'] = count($q);
        // Throttle: every meta write inside the run busts the score cache, so
        // BPS_Score::compute() runs full COUNT(*) queries on every poll. The user
        // doesn't need a fresher number than ~3s during a run.
        $cache_key = 'bps_optimize_status_score';
        $cached = get_transient($cache_key);
        if ($cached === false) {
            $cached = BPS_Score::compute();
            set_transient($cache_key, $cached, 3);
        }
        $s['score'] = $cached;
        return $s;
    }

    /**
     * @return mixed
     */
    public static function pause() { $s = get_option(self::STATE_OPT, []); $s['paused'] = true;  update_option(self::STATE_OPT, $s); return self::status(); }
    /**
     * @return mixed
     */
    public static function resume() { $s = get_option(self::STATE_OPT, []); $s['paused'] = false; update_option(self::STATE_OPT, $s); return self::status(); }
    /**
     * @return mixed
     */
    public static function cancel() {
        // Mark state cancelled briefly so the JS can read it once, then clean up - leaving
        // these options in wp_options after a run wastes a row per run forever.
        $state = array_merge(get_option(self::STATE_OPT, []), ['cancelled' => true]);
        update_option(self::STATE_OPT, $state);
        update_option(self::QUEUE_OPT, []);
        return self::status();
    }

    /**
     * Removes the queue+state options after a run terminates. Called by JS once it has
     * shown the final toast/score so we don't leave per-site rows in wp_options.
     * @return array<mixed>
     */
    public static function cleanup(): array {
        delete_option(self::QUEUE_OPT);
        delete_option(self::STATE_OPT);
        return ['ok' => true];
    }

    /**
     * Process up to $count items in one request. Batching cuts WP-bootstrap overhead by
     * processing several queue entries per /step request - important on shared hosting
     * where each request opens a fresh MySQL connection.
     *
     * Returns:
     *   - 'items' => array of processed items (for the live ticker)
     *   - 'item'  => the LAST processed item (kept for backward-compat with older JS)
     *   - 'state' => current run status
     * @param int $count
     * @return array<mixed>
     */
    public static function step($count = 1): array {
        $count = max(1, min(10, (int) $count));
        $state = get_option(self::STATE_OPT, []);
        if (!empty($state['paused']) || !empty($state['cancelled'])) {
            return ['item' => null, 'items' => [], 'state' => self::status()];
        }

        // Soft mutex: two dashboard tabs polling /step would both slice the same batch and
        // double-process it. A contended tab gets an empty response and simply polls again.
        if (get_transient('bps_optimize_step_lock')) {
            return ['item' => null, 'items' => [], 'state' => self::status()];
        }
        set_transient('bps_optimize_step_lock', 1, 30);

        $queue = get_option(self::QUEUE_OPT, []);
        if (empty($queue)) {
            delete_transient('bps_optimize_step_lock');
            return ['item' => null, 'items' => [], 'state' => self::status()];
        }

        // Slice the batch off the queue and persist the advanced queue BEFORE processing. If
        // a fatal hits during process_item, those items count as attempted (not retried infinitely).
        // Trade: at-most-once attempt per item rather than at-least-once retry. Strongly preferred  - 
        // an item that crashes the optimizer once will likely crash it again, so retrying is worse.
        $batch = array_slice($queue, 0, $count);
        $remaining_queue = array_slice($queue, $count);
        update_option(self::QUEUE_OPT, $remaining_queue);

        // Suspend orphan-list cache busts for the duration of this batch - each
        // ensure_targets call would otherwise force a full orphan-list rebuild,
        // turning a 5-item batch into ~15 rebuilds. Bust ONCE at end of batch.
        $autolink_active = class_exists('BPS_Orphan_Autolink') && BPS_Orphan_Autolink::enabled();
        if ($autolink_active) BPS_Orphan_Autolink::suspend_cache_bust(true);

        $processed = [];
        $done_inc = 0;
        $failed_inc = 0;
        foreach ($batch as $item) {
            $result = self::process_item($item);
            $processed[] = array_merge($item, $result);
            $done_inc++;
            if (!$result['ok']) $failed_inc++;
        }

        if ($autolink_active) {
            BPS_Orphan_Autolink::suspend_cache_bust(false);
            if (class_exists('BPS_Orphan_Detector')) BPS_Orphan_Detector::invalidate();
        }

        // Re-read state before writing: a pause/cancel request that landed while this
        // batch was processing lives in the DB, not in our pre-batch snapshot - writing
        // the snapshot back would silently clear the user's pause/cancel flag.
        $state = get_option(self::STATE_OPT, []);
        $state['done']   = ($state['done'] ?? 0) + $done_inc;
        $state['failed'] = ($state['failed'] ?? 0) + $failed_inc;
        if (count($remaining_queue) === 0) {
            $state['finished'] = current_time('mysql');
            $state['score_after'] = BPS_Score::compute();
        }
        update_option(self::STATE_OPT, $state);

        return [
            'item'  => end($processed) ?: null,
            'items' => $processed,
            'state' => self::status(),
        ];
    }

    /**
     * @param array<mixed, mixed> $item
     * @return array<mixed>
     */
    public static function retry($item): array {
        // The REST route validates too; this guards any other caller from a TypeError
        // (process_item()/array_merge() require an array).
        if (!is_array($item)) {
            return ['item' => null, 'error' => 'invalid item', 'state' => self::status()];
        }
        $result = self::process_item($item);
        return ['item' => array_merge($item, $result), 'state' => self::status()];
    }

    /**
     * Builds a queue from a feature mode map. Each queue item is one of:
     *   - ['type' => 'post',   'post_id' => N, 'title' => …, 'fields' => [focus_kw, meta_desc, …], 'modes' => [field => 'heuristic'|'ai']]
     *   - ['type' => 'orphan', 'post_id' => N, 'title' => …, 'mode' => 'heuristic'|'ai']
     *
     * Features set to 'off' are skipped. Orphans get one item per orphan post.
     *
     * @param array<string,string>|string $features_map Map or legacy mode string.
     * @param bool                         $capped       Out: true when the queue hit the per-run cap.
     * @param int|null $limit
     * @return list<array<string, mixed>>
     */
    private static function build_queue($features_map, $limit = null, &$capped = false) {
        // Legacy: string $scope was 'all'; we accept that and treat it as all-heuristic.
        if (!is_array($features_map)) {
            $features_map = array_fill_keys(self::FEATURES, 'heuristic');
        }

        $queue = [];

        // Per-run cap. Same precedence as before.
        if (is_int($limit) && $limit > 0) {
            $hard_cap = $limit;
        } else {
            $stored = (int) get_option('bps_optimizer_click_max', 0);
            $hard_cap = $stored > 0 ? $stored : (int) apply_filters('bps_optimizer_max_queue', 500);
        }
        $hard_cap = max(1, min(2000, $hard_cap));

        // ---- Post items (kw / desc / seo_title / alt) ----
        $post_features = ['focus_kw', 'meta_desc', 'seo_title', 'image_alt'];
        // Only ENABLED fields go into the candidate query (same list-building as
        // bps_automation_backlog_remaining()). Passing `true` (missing ANY of the four)
        // let posts missing only a disabled field fill the query's LIMIT window, then get
        // filtered out below - starving posts the run could actually fix.
        $enabled_fields = [];
        foreach ($post_features as $f) {
            if (($features_map[$f] ?? 'off') !== 'off') $enabled_fields[] = $f;
        }

        if (!empty($enabled_fields)) {
            $types = ['post', 'page'];
            if (class_exists('WooCommerce')) $types[] = 'product';

            foreach ($types as $t) {
                foreach (binaryph_ai_seo_get_posts_without_keywords($t, false, $enabled_fields) as $p) {
                    if (count($queue) >= $hard_cap) { $capped = true; return $queue; }
                    $missing = self::missing_fields($p->ID);
                    // Filter to fields the user actually opted into.
                    $missing = array_values(array_filter($missing, function ($field) use ($features_map) {
                        return ($features_map[$field] ?? 'off') !== 'off';
                    }));
                    if (empty($missing)) continue;
                    $modes = [];
                    foreach ($missing as $field) {
                        $modes[$field] = $features_map[$field];
                    }
                    $queue[] = [
                        'type'    => 'post',
                        'post_id' => $p->ID,
                        'title'   => $p->post_title,
                        'fields'  => $missing,
                        'modes'   => $modes,
                    ];
                }
            }
        }

        // ---- Orphan items ----
        $orphan_mode = $features_map['orphans'] ?? 'off';
        if ($orphan_mode !== 'off') {
            // Reuse the cached detector list - it already excludes already-linked pages.
            $orphans = BPS_Orphan_Detector::find(2000);
            $autolink_on = class_exists('BPS_Orphan_Autolink') && BPS_Orphan_Autolink::enabled();
            foreach ($orphans as $o) {
                if (count($queue) >= $hard_cap) { $capped = true; return $queue; }
                // Don't reprocess an orphan whose suggestions were cached recently in this mode  - 
                // EXCEPT when autolink is on, because we need to (re)wire `_bps_autolink_targets`
                // even when the suggestions themselves are already cached. process_orphan_item
                // detects fresh cache and skips the AI call but still writes targets.
                $cached = get_post_meta((int) $o['id'], '_bps_orphan_suggestions', true);
                if (BPS_Orphan_Detector::suggestions_fresh($cached, $orphan_mode)) {
                    // If autolink is ON, we only skip if the cache was built when autolink was ON
                    // (meaning we already tried to wire it and failed).
                    if (!$autolink_on || !empty($cached['autolink_attempted'])) {
                        continue;
                    }
                }
                $queue[] = [
                    'type'    => 'orphan',
                    'post_id' => (int) $o['id'],
                    'title'   => $o['title'],
                    'mode'    => $orphan_mode,
                ];
            }
        }

        return $queue;
    }

    /**
     * @param mixed $post_id
     * @return list<string>
     */
    private static function missing_fields($post_id) {
        $missing = [];
        $a = BPS_Adapter_Factory::primary();
        // In dry-run mode a staged _bps_proposed_* value counts as filled - otherwise every
        // run re-generates (and re-bills) the same posts while their values sit staged.
        $dry = get_option('bps_dry_run_mode', '0') === '1';
        $staged = function ($field) use ($dry, $post_id) {
            return $dry && get_post_meta($post_id, '_bps_proposed_' . $field, true) !== '';
        };
        if ($a->get_focus_kw($post_id) === ''  && !$staged('focus_kw'))  $missing[] = 'focus_kw';
        if ($a->get_meta_desc($post_id) === '' && !$staged('meta_desc')) $missing[] = 'meta_desc';
        if ($a->get_seo_title($post_id) === '' && !$staged('seo_title')) $missing[] = 'seo_title';
        $thumb = get_post_thumbnail_id($post_id);
        if ($thumb && empty(get_post_meta($thumb, '_wp_attachment_image_alt', true))
            && !($dry && get_post_meta($thumb, '_bps_proposed_image_alt', true) !== '')) {
            $missing[] = 'image_alt';
        }
        return $missing;
    }

    /**
     * @param mixed $item
     * @return array<mixed>
     */
    private static function process_item($item) {
        $type = $item['type'] ?? 'post';
        if ($type === 'orphan') return self::process_orphan_item($item);

        $post_id = (int) ($item['post_id'] ?? 0);
        $fields = $item['fields'] ?? [];
        if (!$post_id) return ['ok' => false, 'error' => 'invalid post_id'];

        // Per-post capability check - the route gate (bps_manage_seo) is plugin-wide; this prevents
        // an authenticated user with the cap from rewriting posts they cannot otherwise edit.
        if (!current_user_can('edit_post', $post_id)) return ['ok' => false, 'error' => 'no permission for this post'];

        // get_the_title() is display-escaped (wptexturize → &#8217; etc.); decode so the
        // entities don't leak into heuristics, AI prompts and stored keywords/titles.
        $title = html_entity_decode((string) get_the_title($post_id), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (!$title) return ['ok' => false, 'error' => 'post not found'];

        // Per-field mode (new). Falls back to the run-wide mode for legacy queue items
        // that don't carry a per-field map.
        $state = get_option(self::STATE_OPT, []);
        $legacy_mode = self::resolve_mode($state['mode'] ?? null);
        $modes = is_array($item['modes'] ?? null) ? $item['modes'] : [];
        $mode_for = function ($field) use ($modes, $legacy_mode) {
            return $modes[$field] ?? $legacy_mode;
        };
        // Null platform = the load balancer picks the provider per call.
        $platform = null;
        $changed = [];

        // Every AI branch falls back to the heuristic when the provider chain yields
        // nothing - an AI failure must never leave a field empty that the heuristic
        // could have filled (same contract as the cron worker).
        $kw = bps_get_field($post_id, 'focus_kw');
        if (in_array('focus_kw', $fields, true) && $kw === '') {
            $kw = ($mode_for('focus_kw') === 'ai')
                ? binaryph_ai_seo_get_focus_keywords($title, $platform)
                : self::heuristic_focus_kw($title);
            if ($kw === '' && $mode_for('focus_kw') === 'ai') {
                $kw = self::heuristic_focus_kw($title);
            }
            if ($kw !== '') { bps_set_field($post_id, 'focus_kw', $kw, 'optimizer'); $changed[] = 'keyword'; }
        }

        if (in_array('meta_desc', $fields, true) && bps_get_field($post_id, 'meta_desc') === '') {
            if ($mode_for('meta_desc') === 'ai' && $kw !== '') {
                $desc = binaryph_ai_seo_get_meta_description($title, $kw, $platform);
                if ($desc === '') $desc = self::heuristic_meta_desc($post_id);
            } else {
                $desc = self::heuristic_meta_desc($post_id);
            }
            if ($desc !== '') { bps_set_field($post_id, 'meta_desc', $desc, 'optimizer'); $changed[] = 'description'; }
        }

        if (in_array('seo_title', $fields, true) && bps_get_field($post_id, 'seo_title') === '') {
            $stmode = $mode_for('seo_title');
            if ($stmode === 'ai' && $kw !== '') {
                $st = bps_get_seo_title($title, $kw, $platform);
                if ($st === '') $st = self::heuristic_seo_title($post_id, $title);
            } else {
                $st = self::heuristic_seo_title($post_id, $title);
            }
            if ($st !== '') { bps_set_field($post_id, 'seo_title', $st, 'optimizer'); $changed[] = 'title'; }
        }

        if (in_array('image_alt', $fields, true)) {
            $thumb = get_post_thumbnail_id($post_id);
            if ($thumb && empty(get_post_meta($thumb, '_wp_attachment_image_alt', true))) {
                $alt = $kw ?: $title;
                $alt_clean = bps_clamp_alt($alt);
                // Honor dry-run mode: stage the change in shadow meta instead of writing
                // the real alt-text key. Earlier versions wrote `_wp_attachment_image_alt`
                // unconditionally, leaving the dry-run setting half-respected.
                if (get_option('bps_dry_run_mode', '0') === '1') {
                    update_post_meta($thumb, '_bps_proposed_image_alt', $alt_clean);
                } else {
                    update_post_meta($thumb, '_wp_attachment_image_alt', $alt_clean);
                    BPS_Audit_Logger::log($thumb, 'image_alt', '', $alt_clean, 'optimizer');
                }
                $changed[] = 'alt text';
            }
        }

        return ['ok' => true, 'changed' => $changed];
    }

    /**
     * Orphan "fix" = compute and cache internal-link suggestions in post meta. When
     * `bps_orphan_autolink_enabled` is on, also writes the reverse map onto the top-N
     * source-post candidates (`_bps_autolink_targets`) so the front-end `the_content`
     * filter can render a small "Related:" block - turning the cache into an actual
     * orphan fix at render time, not just a manual-placement hint.
     * @param mixed $item
     * @return array<mixed>
     */
    private static function process_orphan_item($item): array {
        $post_id = (int) ($item['post_id'] ?? 0);
        $mode    = ($item['mode'] ?? 'heuristic') === 'ai' ? 'ai' : 'heuristic';
        if (!$post_id) return ['ok' => false, 'error' => 'invalid post_id'];
        // Same per-post capability check as post items - /optimize/retry accepts a
        // client-supplied item, so the plugin-wide route gate alone isn't enough.
        if (!current_user_can('edit_post', $post_id)) return ['ok' => false, 'error' => 'no permission for this post'];

        // Reuse fresh cached suggestions when present - when autolink was toggled on after the
        // last run, build_queue keeps the orphan in the queue (because the autolink targets
        // aren't wired yet) and we'd otherwise burn a redundant AI call rebuilding the same list.
        $autolink_on = class_exists('BPS_Orphan_Autolink') && BPS_Orphan_Autolink::enabled();
        $sugs = null;
        $cached = get_post_meta($post_id, '_bps_orphan_suggestions', true);
        $cache_fresh = BPS_Orphan_Detector::suggestions_fresh($cached, $mode)
            && is_array($cached['suggestions'] ?? null);
        if ($cache_fresh) {
            // Only the HEURISTIC cache needs re-fetching when autolink is newly on: its list
            // was truncated to 5 and ensure_targets wants the larger fallback pool. The AI
            // cache's 3-5 picks are authoritative, so reuse them - re-calling the provider
            // here just to "upgrade the pool" would re-bill for an identical ranking.
            if ($autolink_on && empty($cached['autolink_attempted']) && $mode === 'heuristic') {
                $sugs = null; // old cache truncated to 5; force upgrade to full pool
            } else {
                $sugs = array_values($cached['suggestions']);
            }
        }
        if ($sugs === null) {
            // When autolink is on, fetch a larger heuristic pool so ensure_targets has
            // fallback candidates if popular sources are at cap. AI mode keeps its native
            // 3-5 picks (the AI's own ranking is meant to be authoritative).
            $sugs = ($mode === 'ai' && class_exists('BPS_AI_Helpers'))
                ? BPS_AI_Helpers::internal_link_suggestions($post_id)
                : BPS_Orphan_Detector::similar_pages($post_id, $autolink_on ? 50 : 5);
            $sugs = array_values($sugs);
            if (empty($sugs) && $mode === 'ai') {
                // AI yielded nothing - heuristic fallback so the orphan still gets
                // suggestions (and gets wired when autolink is on) instead of caching
                // an empty list for 24h. Cache keeps mode 'ai' so the next refresh
                // retries the provider.
                $sugs = array_values((array) BPS_Orphan_Detector::similar_pages($post_id, $autolink_on ? 50 : 5));
            }
            $fetched_fresh = true;
        } else {
            $fetched_fresh = false;
        }

        $autolinked = class_exists('BPS_Orphan_Autolink')
            ? (int) BPS_Orphan_Autolink::ensure_targets($post_id, $sugs)
            : 0;

        // Cache AFTER wiring so the wired count is recorded - the freshness check treats
        // zero-wired attempts as retryable on the short TTL instead of parked for a week.
        if ($fetched_fresh) {
            BPS_Orphan_Detector::cache_suggestions($post_id, $mode, $sugs, $autolink_on, $autolinked);
        } elseif ($autolink_on && (empty($cached['autolink_attempted']) || $autolinked > 0)) {
            // We reused the cached suggestions under autolink-on (no re-fetch). Record the
            // wiring outcome through the single writer so the entry gets a FRESH ts (and
            // the retry-backoff counter) - a hand-merged entry kept the old timestamp,
            // so a zero-wired attempt on a >1-day-old cache was stale the moment it was
            // written and the next cron re-burned an AI call minutes later.
            BPS_Orphan_Detector::cache_suggestions($post_id, $mode, $sugs, true,
                max((int) ($cached['wired'] ?? 0), $autolinked));
        }

        $count = count($sugs);
        $changed = [];
        if ($autolinked > 0) {
            $changed[] = $autolinked === 1 ? 'auto-linked from 1 post' : ('auto-linked from ' . $autolinked . ' posts');
        } elseif ($count > 0) {
            $changed[] = $count . ' suggestion' . ($count === 1 ? '' : 's');
        } else {
            $changed[] = 'no matches';
        }
        return ['ok' => true, 'changed' => $changed];
    }

    /**
     * Keyword from title - strip stopwords + punctuation, take up to 3 meaningful words.
     * Cheap, no external calls, locale-naive but works well for English/Latin scripts.
     * @param string $title
     */
    public static function heuristic_focus_kw($title): string {
        $title = wp_strip_all_tags((string) $title);
        $title = trim($title);
        if ($title === '') return '';
        $words = preg_split('/[\s\-_:|,.\/]+/u', $title) ?: [];
        $stop = ['the','a','an','and','or','of','to','in','on','for','with','by','at','from','as','is','are','be','this','that','your','our','my','how','what','when','why','vs','via'];
        $picked = [];
        foreach ($words as $w) {
            $w = trim($w);
            if ($w === '') continue;
            $lc = function_exists('mb_strtolower') ? mb_strtolower($w) : strtolower($w);
            if (in_array($lc, $stop, true)) continue;
            $picked[] = $w;
            if (count($picked) >= 3) break;
        }
        // Stopword-only titles return empty so the caller treats the post as "no keyword
        // could be derived" instead of writing a useless all-stopword keyword.
        if (empty($picked)) return '';
        $kw = implode(' ', $picked);
        return function_exists('mb_strtolower') ? mb_strtolower($kw) : strtolower($kw);
    }

    /**
     * Smart-format an SEO title. Strategy:
     *  - Use the post title verbatim when it's a sensible length (≤ 60 chars).
     *  - Append " | Site Name" when there's room and the title doesn't already end with the brand.
     *  - Trim at a word boundary to fit Google's ~60-char display window when the title is too long.
     * No external calls; safe locale-naive output.
     * @param mixed $post_id
     * @param string $title
     * @return string|null
     */
    public static function heuristic_seo_title($post_id, $title = '') {
        if ($title === '') $title = html_entity_decode((string) get_the_title($post_id), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = trim(wp_strip_all_tags((string) $title));
        if ($title === '') return '';

        $site_name = trim((string) get_bloginfo('name'));
        $sep = ' | ';
        $max = 60;

        // Already includes the brand or there's no brand to append.
        $brand_already = $site_name !== '' && stripos($title, $site_name) !== false;
        if (!$brand_already && $site_name !== '') {
            $combined = $title . $sep . $site_name;
            if (function_exists('mb_strlen') ? (mb_strlen($combined) <= $max) : (strlen($combined) <= $max)) {
                return $combined;
            }
        }

        // Title too long for the display window - trim at a word boundary near the limit.
        $len = function_exists('mb_strlen') ? mb_strlen($title) : strlen($title);
        if ($len > $max) {
            $trimmed = function_exists('mb_substr') ? mb_substr($title, 0, $max) : substr($title, 0, $max);
            $last_space = function_exists('mb_strrpos') ? mb_strrpos($trimmed, ' ') : strrpos($trimmed, ' ');
            if ($last_space !== false && $last_space > ($max / 2)) {
                $trimmed = function_exists('mb_substr') ? mb_substr($trimmed, 0, $last_space) : substr($trimmed, 0, $last_space);
            }
            return preg_replace('/[\s.,;:\-\x{2013}\x{2014}]+$/u', '', $trimmed);
        }

        return $title;
    }

    /**
     * Meta description from post excerpt, falling back to first ~155 chars of stripped
     * content, then to the post title (page-builder posts often have empty post_content).
     * Entities are decoded (&amp; → &) and the cut lands on a word boundary - a mid-word
     * chop looks broken in search results.
     * @param mixed $post_id
     * @return mixed
     */
    public static function heuristic_meta_desc($post_id) {
        $post = get_post($post_id);
        if (!$post) return '';
        $excerpt = has_excerpt($post_id) ? wp_strip_all_tags((string) get_the_excerpt($post)) : '';
        if ($excerpt === '') {
            $content = wp_strip_all_tags(strip_shortcodes((string) $post->post_content));
            $content = preg_replace('/\s+/u', ' ', $content);
            $excerpt = trim((string) $content);
        }
        if ($excerpt === '') {
            $excerpt = trim(wp_strip_all_tags((string) $post->post_title));
        }
        $excerpt = wp_specialchars_decode($excerpt, ENT_QUOTES);
        $excerpt = preg_replace('/\s+/u', ' ', $excerpt);
        $excerpt = trim((string) $excerpt);
        if ($excerpt === '') return '';
        if (function_exists('bps_clamp_ai_length')) return bps_clamp_ai_length($excerpt, 155);
        return function_exists('mb_substr') ? mb_substr($excerpt, 0, 155) : substr($excerpt, 0, 155);
    }

    /**
     * "See what will change first" - builds the same queue a real run would use, honoring
     * the saved per-feature mode map (features set to 'off' are excluded). Earlier versions
     * previewed an all-heuristic map, so the list disagreed with what Optimize actually did.
     * @param mixed $features
     * @return mixed
     */
    public static function preview($features = null) {
        return self::build_queue(self::resolve_features(is_array($features) ? $features : null));
    }
}
