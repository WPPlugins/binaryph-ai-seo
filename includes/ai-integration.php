<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * @param mixed $ai_platform
 * @param array<mixed> $opts
 * @param string $title
 * @return mixed
 */
function binaryph_ai_seo_get_focus_keywords($title, $ai_platform = null, $opts = []) {
    $title = bps_strip_for_prompt($title);
    $locale_hint = bps_locale_hint();
    $prompt = sprintf(
        "Analyze this title and return ONE short SEO focus keyword (a single contiguous phrase, 1-5 words, taken from the title in original word order). Return ONLY the keyword. No quotes, no labels, no explanation.%s\n\nTitle: %s",
        $locale_hint, $title
    );
    // Text features are search-eligible: providers whose search toggle is on get
    // live SERP context (native grounding or injected results). Image alt never does.
    if (!isset($opts['search_query'])) $opts['search_query'] = $title;
    return bps_clamp_ai_length(bps_call_ai($prompt, $ai_platform, $opts), 80);
}

/**
 * @param mixed $ai_platform
 * @param mixed $keyword
 * @param array<mixed> $opts
 * @param string $title
 * @return mixed
 */
function binaryph_ai_seo_get_meta_description($title, $keyword, $ai_platform = null, $opts = []) {
    $title = bps_strip_for_prompt($title);
    $keyword = bps_strip_for_prompt($keyword);
    $locale_hint = bps_locale_hint();
    $prompt = sprintf(
        "Write a compelling meta description for an article titled \"%s\". Naturally include the keyword \"%s\". Maximum 155 characters. Return ONLY the description text. No quotes, no labels.%s",
        $title, $keyword, $locale_hint
    );
    if (!isset($opts['search_query'])) $opts['search_query'] = trim($title . ' ' . $keyword);
    return bps_clamp_ai_length(bps_call_ai($prompt, $ai_platform, $opts), 160);
}

/**
 * @param mixed $ai_platform
 * @param mixed $keyword
 * @param array<mixed> $opts
 * @param string $title
 * @return mixed
 */
function bps_get_seo_title($title, $keyword, $ai_platform = null, $opts = []) {
    $title = bps_strip_for_prompt($title);
    $keyword = bps_strip_for_prompt($keyword);
    $locale_hint = bps_locale_hint();
    $prompt = sprintf(
        "Write a click-worthy SEO title for an article currently titled \"%s\" with focus keyword \"%s\". Maximum 60 characters. Include the keyword near the start. Return ONLY the title text.%s",
        $title, $keyword, $locale_hint
    );
    if (!isset($opts['search_query'])) $opts['search_query'] = trim($title . ' ' . $keyword);
    // Clamp to the same 60 the prompt asks for and the metabox input's maxlength enforces  - 
    // a 61-70 char value was saved, then silently truncated by the browser on the next edit.
    return bps_clamp_ai_length(bps_call_ai($prompt, $ai_platform, $opts), 60);
}

/**
 * Defensive length clamp for AI output. Prompts ask for 155/60-char maximums but models
 * routinely overrun; an over-long snippet gets truncated mid-word by Google anyway, so
 * trim at a word boundary near the limit instead of persisting the overrun.
 * @param int $max
 * @param mixed $text
 * @return string|null
 */
function bps_clamp_ai_length($text, $max) {
    if (!is_string($text) || $text === '') return '';
    $len = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
    if ($len <= $max) return $text;
    $cut = function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
    $last_space = function_exists('mb_strrpos') ? mb_strrpos($cut, ' ') : strrpos($cut, ' ');
    if ($last_space !== false && $last_space > ($max / 2)) {
        $cut = function_exists('mb_substr') ? mb_substr($cut, 0, $last_space) : substr($cut, 0, $last_space);
    }
    return preg_replace('/[\s.,;:\-\x{2013}\x{2014}\x{2026}]+$/u', '', $cut);
}

/**
 * @param mixed $ai_platform
 * @param string $context
 * @param string $image_url
 * @param array<mixed> $opts
 * @return mixed
 */
function bps_get_image_alt($context, $image_url = '', $ai_platform = null, $opts = []) {
    $context = bps_strip_for_prompt($context);
    $image_url = $image_url ? esc_url_raw($image_url) : '';
    if ($image_url && !preg_match('#^https?://#i', $image_url)) $image_url = '';
    $locale_hint = bps_locale_hint();
    $prompt = sprintf("Describe this image in 5-12 plain words for an HTML alt attribute. No quotes, no labels.%s Context: %s", $locale_hint, $context);
    $opts = is_array($opts) ? $opts : [];
    $opts['image_url'] = $image_url;
    return bps_clamp_ai_length(bps_call_ai($prompt, $ai_platform, $opts), BPS_ALT_MAX_CHARS);
}

/**
 * Alt text as stored: plain text, at most BPS_ALT_MAX_CHARS (125), cut at a word boundary.
 * Screen readers and image search both stop paying attention after roughly that length.
 *
 * @param mixed $alt
 */
function bps_clamp_alt($alt): string {
    return (string) bps_clamp_ai_length(sanitize_text_field((string) $alt), BPS_ALT_MAX_CHARS);
}

function bps_locale_hint(): string {
    if (get_option('bps_locale_aware_prompts', '1') !== '1') return '';
    $locale = get_locale();
    if (!$locale || $locale === 'en_US' || $locale === 'en_GB') return '';
    return " Respond in language: $locale.";
}

/**
 * Per-call telemetry shared between the executor, bps_call_ai, and callers (cron
 * strike/budget logic, the REST test button). One logical bps_call_ai invocation =
 * one state window; callers that invoke the executor directly reset it themselves.
 *
 *  status:      none|cache|budget|no_chain|ok|empty|error
 *               'empty' = at least one provider answered (HTTP < 400) but the model
 *               produced nothing usable - evidence about the CONTENT, strike-eligible.
 *               'error' = every provider failed/was skipped - evidence about the
 *               PROVIDERS, never a strike.
 *  dispatched:  count of HTTP requests actually sent (0 on cache hit / budget gate /
 *               empty chain - the cron must not burn its AI quota on those).
 *  errors:      provider => reason; flushed into ONE notice only when the whole chain
 *               fails, so a successful failover no longer leaves scary error notices.
 * @return mixed
 */
function &bps_ai_call_state() {
    static $state = ['status' => 'none', 'dispatched' => 0, 'errors' => [], 'saw_empty' => false, 'deadline_skips' => 0, 'img_fails' => 0];
    return $state;
}

function bps_ai_state_reset(): void {
    $s =& bps_ai_call_state();
    $s = ['status' => 'none', 'dispatched' => 0, 'errors' => [], 'saw_empty' => false, 'deadline_skips' => 0, 'img_fails' => 0];
}

/**
 * @internal Executor-side: record why one provider attempt produced nothing.
 * @param string $msg
 * @param mixed $platform
 */
function bps_ai_note_error($platform, $msg): void {
    $s =& bps_ai_call_state();
    $s['errors'][(string) $platform] = (string) $msg;
}

/** @internal Executor-side: an HTTP request is actually leaving the server. */
function bps_ai_note_dispatch(): void {
    $s =& bps_ai_call_state();
    $s['dispatched']++;
}

/** @internal Executor-side: a provider answered but with an empty/unusable completion. */
function bps_ai_note_empty_completion(): void {
    $s =& bps_ai_call_state();
    $s['saw_empty'] = true;
}

/**
 * @internal A provider was skipped purely because the caller's time budget ran out  - 
 * a routine cron condition, not a provider failure. Tracked separately so a call whose
 * ONLY "failures" are deadline skips ends as status 'deadline' with no error notice.
 * @param mixed $platform
 */
function bps_ai_note_deadline_skip($platform): void {
    $s =& bps_ai_call_state();
    $s['errors'][(string) $platform] = __('skipped (run time budget spent)', 'binaryph-ai-seo');
    $s['deadline_skips']++;
}

/**
 * @internal The IMAGE could not be downloaded/inlined - a per-image problem, unlike
 * the run-level zero-dispatch skips (vision gate, budget, deadline). Alt callers use
 * this to decide between heuristic-filling THIS image (converges: the image itself is
 * the blocker) and deferring the whole batch (nothing can succeed this run).
 * @param mixed $platform
 */
function bps_ai_note_image_fetch_failure($platform): void {
    $s =& bps_ai_call_state();
    $s['errors'][(string) $platform] = __('image download failed', 'binaryph-ai-seo');
    $s['img_fails']++;
}

function bps_ai_last_call_image_failed(): bool {
    return bps_ai_call_state()['img_fails'] > 0;
}

/**
 * @return mixed
 */
function bps_ai_last_call_status() {
    return bps_ai_call_state()['status'];
}

function bps_ai_last_call_dispatched(): bool {
    return bps_ai_call_state()['dispatched'] > 0;
}

/** @return array<string,string> provider => failure reason for the last call window. */
function bps_ai_last_call_errors() {
    return bps_ai_call_state()['errors'];
}

/**
 * High-level AI dispatch with: cache, budget gate, load-balanced provider chain with
 * failover (BPS_AI_Router), per-provider search context, response cleanup.
 * Returns string (cleaned) or '' on hard failure.
 *
 * Recognized $opts: image_url, search_query, fresh, raw (skip the one-liner cleanup  - 
 * JSON-returning features died when the cleaner reduced fenced replies to '{'),
 * deadline (absolute unix ts - stop starting new provider attempts past it).
 * @param mixed $opts
 * @param mixed $platform
 * @param mixed $prompt
 * @return mixed
 */
function bps_call_ai($prompt, $platform = null, $opts = []) {
    bps_ai_state_reset();
    $state =& bps_ai_call_state();

    // Cache key includes a config version (bumped when routing/search settings change  - 
    // the same prompt can legitimately produce different output under a new config) and
    // the search query, since injected SERP context changes the effective prompt. The
    // raw flag is keyed too so a cleaned value never cross-serves a raw caller.
    $cache_key = 'bps_ai_' . md5(
        $prompt . '|' . ($opts['image_url'] ?? '')
        . '|' . ($opts['search_query'] ?? '')
        . '|' . (empty($opts['raw']) ? '' : 'raw')
        . '|v' . (int) get_option('bps_ai_cache_ver', 1)
    );
    // opts.fresh bypasses the read side of the cache - used by the interactive
    // "Regenerate" buttons, where clicking again means "give me a DIFFERENT take",
    // not the same cached line for the next hour. The result is still written back.
    if (empty($opts['fresh'])) {
        $cached = get_transient($cache_key);
        if ($cached !== false) {
            $state['status'] = 'cache';
            return $cached;
        }
    }

    if (!bps_within_budget()) {
        $state['status'] = 'budget';
        bps_remember_admin_notice(__('Monthly AI budget reached. Generation paused.', 'binaryph-ai-seo'), 'warning');
        return '';
    }

    $chain = bps_provider_chain($platform);
    if (empty($chain)) {
        // Reachable when every enabled provider fails is_configured (missing keys, keys
        // that no longer decrypt, openwebui without a URL). The old code fell through to
        // a notice ending in "Last error: " with nothing after the colon.
        $state['status'] = 'no_chain';
        bps_remember_admin_notice(__('No AI provider is enabled and configured: check Settings → AI & Search (API keys may be missing or failed to decrypt).', 'binaryph-ai-seo'), 'error');
        return '';
    }

    $deadline = (int) ($opts['deadline'] ?? 0);
    foreach ($chain as $p) {
        if ($deadline > 0 && time() >= $deadline) {
            bps_ai_note_deadline_skip($p);
            break;
        }
        $result = binaryph_ai_seo_execute_api_call($prompt, $p, $opts);
        if (!empty($result) && !empty($result[0])) {
            $clean = empty($opts['raw']) ? bps_clean_ai_response($result[0]) : trim((string) $result[0]);
            if ($clean !== '') {
                set_transient($cache_key, $clean, HOUR_IN_SECONDS);
                $state['status'] = 'ok';
                return $clean;
            }
            // The provider answered; the cleaner reduced it to nothing. That's content
            // evidence (strike-eligible), not a provider failure.
            bps_ai_note_error($p, __('response cleaned to empty', 'binaryph-ai-seo'));
            bps_ai_note_empty_completion();
        }
    }

    // A call that never dispatched and whose only "failures" are time-budget skips is a
    // routine truncated-run condition - not a provider outage. Give it its own terminal
    // status (inconclusive to the cron's strike logic) and skip the scary error notice.
    if ($state['dispatched'] === 0 && !$state['saw_empty']
            && $state['deadline_skips'] > 0 && count($state['errors']) === $state['deadline_skips']) {
        $state['status'] = 'deadline';
        return '';
    }

    $state['status'] = $state['saw_empty'] ? 'empty' : 'error';
    $parts = [];
    foreach ($state['errors'] as $p => $why) {
        $parts[] = "$p: $why";
    }
    $detail = $parts ? implode('; ', array_slice($parts, -3)) : __('no provider produced a response', 'binaryph-ai-seo');
    /* translators: %s: per-provider failure reasons for the AI call that failed */
    bps_remember_admin_notice(sprintf(__('AI generation failed across all providers. %s', 'binaryph-ai-seo'), $detail), 'error');
    return '';
}

/**
 * Ordered provider chain for one call. Delegates to the load balancer (strategy,
 * rotation, cooldown-aware failover). Signature kept for back-compat - third-party
 * code that calls this still gets a plain array of provider ids.
 * @param mixed $preferred
 * @return array<mixed>
 */
function bps_provider_chain($preferred = null) {
    if (class_exists('BPS_AI_Router')) {
        return BPS_AI_Router::chain($preferred);
    }
    $chain_str = (string) get_option('bps_fallback_chain', 'pollinations,openrouter,gemini');
    $chain = array_values(array_filter(array_map('trim', explode(',', $chain_str))));
    if ($preferred) array_unshift($chain, $preferred);
    return array_values(array_unique($chain));
}

/**
 * True when at least one provider that the user might actually use is configured.
 * With the load balancer present this is exactly "the pool is non-empty" - the same
 * set bps_call_ai() will route to. Local providers (ollama) only count when
 * deliberately enabled/chosen, so the dashboard AI toggles don't claim AI works on a
 * site that never set anything up.
 * @return bool
 */
function bps_has_any_provider_configured() {
    // pool() = providers that are ENABLED in the load balancer AND have credentials (or
    // a local endpoint) in place. Counting any stored key instead made a key left behind
    // for a provider the user disabled read as "configured": AI mode was never
    // downgraded to the heuristic, and every call died with an empty chain.
    if (class_exists('BPS_AI_Router')) return !empty(BPS_AI_Router::pool());

    // Fallback for a partial deploy missing the router file (this function is exactly
    // what fallback code paths reach, so it must not fatal on the same missing class):
    // any registry provider with a usable key.
    $default = (string) get_option('bps_default_ai', '');
    foreach (BPS_Providers::ids() as $p) {
        if ($p === 'ollama') {
            if ($p === $default) return true; // user explicitly chose local
            continue; // don't auto-claim ollama otherwise
        }
        $stored = get_option("bps_{$p}_api_key", '');
        if (!$stored) $stored = get_option("binaryph_ai_seo_{$p}_api_key", '');
        // A stored key only counts if it's usable: an encrypted blob that no
        // longer decrypts (salt rotation, migrated DB) would otherwise make the
        // dashboard AI toggles claim a provider exists while every call fails.
        if ($stored && (BPS_Crypto::decrypt($stored) !== '' || !BPS_Crypto::is_encrypted($stored))) return true;
    }
    return false;
}

/**
 * @return bool
 */
function bps_within_budget() {
    $cap = (int) get_option('bps_monthly_budget_cents', 0);
    if ($cap <= 0) return true;
    global $wpdb;
    $table = $wpdb->prefix . 'bps_ai_calls';
    $month_start = wp_date('Y-m-01 00:00:00');
    // $table = $wpdb->prefix . 'bps_ai_calls' (custom table, hard-coded suffix); safe-by-construction.
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
    $sum = (float) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(est_cost_cents),0) FROM $table WHERE created_at >= %s", $month_start));
    return $sum < $cap;
}

/**
 * @param string $msg
 * @param string $type
 */
function bps_remember_admin_notice($msg, $type = 'info'): void {
    $notices = get_transient('bps_admin_notices') ?: [];
    $notices[] = ['msg' => $msg, 'type' => $type, 'time' => time()];
    set_transient('bps_admin_notices', array_slice($notices, -5), HOUR_IN_SECONDS);
}

add_action('admin_notices', function () {
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    $on_plugin_page = $screen && (strpos($screen->id, 'binaryph-seo') !== false || $screen->id === 'dashboard');
    if (!$on_plugin_page) return;

    if (get_option('bps_dry_run_mode', '0') === '1' && BPS_Capabilities::user_can()) {
        $staged = function_exists('bps_staged_changes_count') ? bps_staged_changes_count() : 0;
        echo '<div class="notice notice-warning"><p><strong>' . esc_html__('Dry-run mode is on.', 'binaryph-ai-seo') . '</strong> ';
        echo esc_html__('Generated content is staged but not applied to your live site, and orphan auto-link rendering is paused.', 'binaryph-ai-seo') . ' ';
        if ($staged > 0) {
            /* translators: %d: number of staged dry-run values */
            echo esc_html(sprintf(_n('%d value is staged for review.', '%d values are staged for review.', $staged, 'binaryph-ai-seo'), $staged)) . ' ';
        }
        echo '<a href="' . esc_url(admin_url('admin.php?page=binaryph-seo-settings&tab=advanced')) . '">' . esc_html__('Review in Settings → Advanced', 'binaryph-ai-seo') . '</a>';
        echo '</p></div>';
    }

    // WP-Cron health: the daily automation is the plugin's install-and-forget engine. If the
    // event is queued but hours overdue, WP-Cron isn't firing (DISABLE_WP_CRON without a real
    // cron job, or zero site traffic) - tell the user instead of silently doing nothing.
    // The inverse failure was previously invisible: AI features enabled but the schedule
    // itself off (Automation checkbox unticked) - the dashboard toggle read "On - every
    // feature uses AI on the daily cron" while the cron handler returned on line 1.
    if (get_option('bps_schedule_enabled', '0') !== '1' && BPS_Capabilities::user_can()
            && class_exists('BPS_Optimizer') && in_array('ai', BPS_Optimizer::resolve_features(), true)) {
        echo '<div class="notice notice-warning"><p><strong>' . esc_html__('[BinaryPH AI SEO] AI features are on, but scheduled automation is disabled.', 'binaryph-ai-seo') . '</strong> ';
        echo esc_html__('The daily run will not happen until you re-enable it.', 'binaryph-ai-seo') . ' ';
        echo '<a href="' . esc_url(admin_url('admin.php?page=binaryph-seo-settings&tab=automation')) . '">' . esc_html__('Enable in Settings → Automation', 'binaryph-ai-seo') . '</a>';
        echo '</p></div>';
    }

    if (get_option('bps_schedule_enabled', '0') === '1' && BPS_Capabilities::user_can()) {
        $next = wp_next_scheduled('binaryph_ai_seo_cron_hook');
        if ($next && (time() - $next) > 6 * HOUR_IN_SECONDS) {
            echo '<div class="notice notice-warning"><p><strong>' . esc_html__('[BinaryPH AI SEO] Scheduled automation appears stalled.', 'binaryph-ai-seo') . '</strong> ';
            /* translators: %d: number of hours the scheduled run is overdue */
            echo esc_html(sprintf(__('The daily run is %d+ hours overdue, which usually means WP-Cron is not firing on this host.', 'binaryph-ai-seo'), (int) floor((time() - $next) / HOUR_IN_SECONDS))) . ' ';
            if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
                echo esc_html__('DISABLE_WP_CRON is set: add a real cron job that requests wp-cron.php every few minutes.', 'binaryph-ai-seo');
            } else {
                echo esc_html__('Low-traffic sites may need a real cron job that requests wp-cron.php every few minutes.', 'binaryph-ai-seo');
            }
            echo '</p></div>';
        }
    }

    // Queued notices carry provider/key diagnostics and are consumed on display - a
    // non-SEO-manager landing on the dashboard must neither see nor swallow them.
    if (!BPS_Capabilities::user_can()) return;
    $notices = get_transient('bps_admin_notices');
    if (!$notices) return;
    foreach ($notices as $n) {
        $type = in_array($n['type'], ['info','success','warning','error'], true) ? $n['type'] : 'info';
        echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>';
        echo esc_html('[BinaryPH AI SEO] ' . $n['msg']);
        echo '</p></div>';
    }
    delete_transient('bps_admin_notices');
});

/**
 * Low-level provider call, registry-driven (BPS_Providers). Returns ['raw text'] on
 * success, [] on failure. Handles per-provider search decoration:
 *  - native: gemini google_search tool / groq compound model swap / openrouter web plugin
 *  - external: BPS_Search results prepended to the prompt (cached, so chain failover
 *    doesn't repeat the search)
 * Failures feed the router's cooldown so the load balancer routes around sick providers.
 * @param mixed $ai_platform
 * @param mixed $opts
 * @param mixed $prompt
 * @return array<mixed>
 */
function binaryph_ai_seo_execute_api_call($prompt, $ai_platform, $opts = []): array {
    $def = BPS_Providers::get($ai_platform);
    if (!$def) {
        bps_ai_note_error($ai_platform, __('unknown provider', 'binaryph-ai-seo'));
        return [];
    }

    $api_key = BPS_Providers::api_key($ai_platform);

    // Local providers need no key. Every other provider requires one. Only surface the
    // admin notice when this provider was the *primary* - fallback-chain skips for
    // missing keys are an expected/healthy state and shouldn't spam the UI.
    if ($api_key === '' && !empty($def['needs_key'])) {
        bps_ai_note_error($ai_platform, __('no API key', 'binaryph-ai-seo'));
        if ($ai_platform === get_option('bps_default_ai', 'pollinations')) {
            bps_remember_admin_notice(sprintf(
                /* translators: %s: name of the AI provider (e.g. "gemini", "openrouter") */
                __('No API key set for %s. Add one in Settings → AI & Search.', 'binaryph-ai-seo'),
                $ai_platform
            ), 'warning');
        }
        return [];
    }

    $model = BPS_Providers::model_for($ai_platform);
    $image_url = $opts['image_url'] ?? '';

    // A caller-supplied deadline caps how long this attempt may take, so one slow
    // provider can't blow the cron's whole wall-clock budget from inside a single call.
    // Computed BEFORE the vision gate: the gate's on-demand model-list fetch is itself
    // a network call and must be skipped or clamped when time is nearly spent.
    $deadline = (int) ($opts['deadline'] ?? 0);
    $remaining = 0;
    if ($deadline > 0) {
        $remaining = $deadline - time();
        if ($remaining <= 3) {
            bps_ai_note_deadline_skip($ai_platform);
            return [];
        }
    }

    // Image calls need a vision-capable model - skip the provider instead of burning a
    // doomed request when the model list says the selected model can't see.
    if ($image_url) {
        $gate_timeout = ($deadline > 0) ? max(0, min(15, $remaining - 3)) : 15;
        if (!BPS_Providers::model_supports_vision($ai_platform, $model, $gate_timeout)) {
            /* translators: %s: id of the AI model that cannot process images */
            bps_ai_note_error($ai_platform, sprintf(__('model %s is not vision-capable', 'binaryph-ai-seo'), $model));
            return [];
        }
    }

    // ---- Search decoration ----
    $search_query = trim((string) ($opts['search_query'] ?? ''));
    $search_mode = ($search_query !== '' && class_exists('BPS_AI_Router')) ? BPS_AI_Router::search_mode($ai_platform) : '';
    $native_kind = ($search_mode === 'native') ? BPS_Providers::supports_native_search($ai_platform) : '';
    if ($search_mode === 'external') {
        $results = BPS_Search::query($search_query);
        if (!empty($results)) {
            $prompt = BPS_Search::format_for_prompt($results, $search_query) . $prompt;
        }
    }

    // Recompute after the gate and the search - the model-list fetch and an external
    // search are network calls too (a search agent can take 10s+). Working the timeout
    // out before them let the attempt run past the caller's deadline.
    $timeout = 30;
    if ($deadline > 0) {
        $remaining = $deadline - time();
        if ($remaining <= 3) {
            bps_ai_note_deadline_skip($ai_platform);
            return [];
        }
        $timeout = min(30, max(5, $remaining));
    }

    $endpoint = $def['endpoint'];
    $headers = ['Content-Type' => 'application/json'];
    $body = '';

    switch ($def['family']) {
        case 'gemini':
            $endpoint = str_replace('{model}', rawurlencode($model), $endpoint);
            // Header auth (current docs) rather than ?key= - keeps the key out of URL logs.
            $headers['x-goog-api-key'] = $api_key;
            $parts = [['text' => $prompt]];
            if ($image_url) {
                $img_data = bps_fetch_image_base64($image_url, min(15, $timeout));
                if (!$img_data) {
                    // Proceeding without the image would make the model hallucinate a
                    // description of an image it never saw - and that invented alt text
                    // gets written as real. Skip; the chain (or the caller's heuristic
                    // fallback) handles it. Not a provider failure: no cooldown.
                    bps_ai_note_image_fetch_failure($ai_platform);
                    return [];
                }
                $parts[] = ['inline_data' => ['mime_type' => $img_data['mime'], 'data' => $img_data['data']]];
            }
            $payload = ['contents' => [['parts' => $parts]]];
            if ($native_kind === 'gemini_tool') {
                // Server-side Google Search grounding; empty object = default config.
                $payload['tools'] = [['google_search' => new stdClass()]];
            }
            $body = wp_json_encode($payload);
            break;

        case 'ollama':
            $payload = ['model' => $model, 'prompt' => $prompt, 'stream' => false];
            if ($image_url) {
                $img_data = bps_fetch_image_base64($image_url, min(15, $timeout));
                if (!$img_data) {
                    bps_ai_note_image_fetch_failure($ai_platform);
                    return [];
                }
                $payload['images'] = [$img_data['data']];
            }
            $body = wp_json_encode($payload);
            break;

        case 'openai':
        default:
            if ($ai_platform === 'openwebui') {
                $instance_url = get_option('bps_openwebui_instance_url', get_option('binaryph_ai_seo_openwebui_instance_url', ''));
                if (empty($instance_url)) {
                    bps_ai_note_error($ai_platform, __('no instance URL configured', 'binaryph-ai-seo'));
                    return [];
                }
                $endpoint = rtrim($instance_url, '/') . '/api/chat/completions';
            }
            if ($api_key !== '') $headers['Authorization'] = "Bearer $api_key";
            if ($ai_platform === 'openrouter') {
                $headers['HTTP-Referer'] = home_url('/');
                $headers['X-Title'] = get_bloginfo('name');
            }
            if ($image_url && !empty($def['inline_images'])) {
                // Provider rejects remote image URLs (e.g. Cerebras) - inline as a data URI.
                // Fetch failure skips the provider: sending the text-only "describe this
                // image" prompt would persist a hallucinated description as real alt text.
                $img_data = bps_fetch_image_base64($image_url, min(15, $timeout));
                if (!$img_data) {
                    bps_ai_note_image_fetch_failure($ai_platform);
                    return [];
                }
                $image_url = "data:{$img_data['mime']};base64,{$img_data['data']}";
            }
            $content = $image_url
                ? [['type' => 'text', 'text' => $prompt], ['type' => 'image_url', 'image_url' => ['url' => $image_url]]]
                : $prompt;
            $payload = ['messages' => [['role' => 'user', 'content' => $content]]];
            if ($native_kind === 'groq_compound' && !$image_url) {
                // Groq's built-in web search IS the compound system - the request routes
                // through it instead of the selected model (no tool definitions needed).
                // Never on image calls: the vision gate validated the SELECTED model, and
                // compound-mini rejects multimodal content arrays.
                $payload['model'] = 'groq/compound-mini';
            } else {
                $payload['model'] = $model;
            }
            if ($native_kind === 'openrouter_plugin') {
                // Note: the web plugin bills per request even on ':free' models.
                $payload['plugins'] = [['id' => 'web', 'max_results' => (int) BPS_Search::config()['results']]];
            }
            $body = wp_json_encode($payload);
            break;
    }

    bps_ai_note_dispatch();
    $sent_at = microtime(true);
    $response = wp_remote_post($endpoint, [
        'headers' => $headers,
        'body'    => $body,
        'timeout' => $timeout,
    ]);

    if (is_wp_error($response)) {
        $msg = $response->get_error_message();
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log("[binaryph-ai-seo] {$ai_platform} request failed: $msg"); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
        // The caller's deadline cut this attempt short (under the normal 30s) and it then
        // ran out of time: the run's time budget ended, the provider did not fail. Booking
        // it as a provider failure put healthy but slow providers on cooldown every night.
        if ($timeout < 30 && (microtime(true) - $sent_at) >= $timeout - 1) {
            /* translators: %d: seconds the AI provider was given to answer */
            $msg = sprintf(__('no answer in the %ds left of the run time budget', 'binaryph-ai-seo'), $timeout);
            bps_ai_note_error($ai_platform, $msg);
            bps_log_ai_call($ai_platform, $model, 0, 0, 0, false, $msg);
            return [];
        }
        bps_ai_note_error($ai_platform, $msg);
        bps_log_ai_call($ai_platform, $model, 0, 0, 0, false, $msg);
        if (class_exists('BPS_AI_Router')) BPS_AI_Router::record_failure($ai_platform);
        return [];
    }

    $code = wp_remote_retrieve_response_code($response);
    $raw_body = wp_remote_retrieve_body($response);
    if ($code >= 400) {
        $excerpt = substr((string) $raw_body, 0, 400);
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log("[binaryph-ai-seo] {$ai_platform} HTTP $code: $excerpt"); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }

        // Try to extract a human-friendly error from common JSON shapes (Pollinations, OpenAI, Gemini).
        $msg = "HTTP $code";
        $parsed = json_decode($raw_body, true);
        if (is_array($parsed)) {
            $candidate = $parsed['error']['message'] ?? $parsed['error']['code'] ?? $parsed['message'] ?? null;
            if (is_string($candidate) && $candidate !== '') $msg = $candidate;
        }
        if ($code === 401 || $code === 403) {
            /* translators: 1: AI provider name; 2: detailed error message returned by the provider */
            $msg = sprintf(__('%1$s rejected the API key (%2$s). Check Settings → AI & Search.', 'binaryph-ai-seo'), $ai_platform, $msg);
        } elseif ($code === 402) {
            /* translators: %s: AI provider name */
            $msg = sprintf(__('%s reports insufficient balance. Top up at the provider dashboard.', 'binaryph-ai-seo'), $ai_platform);
        } else {
            // OpenRouter wraps upstream failures: error.metadata carries WHICH upstream
            // broke and its verbatim body. Without it the notice is an undiagnosable
            // "openrouter error: Provider returned error".
            $meta = is_array($parsed) ? ($parsed['error']['metadata'] ?? null) : null;
            if (is_array($meta)) {
                $upstream = is_string($meta['provider_name'] ?? null) ? $meta['provider_name'] : '';
                $raw = $meta['raw'] ?? '';
                if (!is_string($raw)) $raw = (string) wp_json_encode($raw);
                $detail = trim($upstream . ($raw !== '' ? ': ' . substr($raw, 0, 200) : ''));
                if ($detail !== '') $msg .= " [$detail]";
            }
            /* translators: 1: AI provider name; 2: detailed error message returned by the provider */
            $msg = sprintf(__('%1$s error: %2$s', 'binaryph-ai-seo'), $ai_platform, $msg);
        }
        bps_ai_note_error($ai_platform, $msg);
        bps_log_ai_call($ai_platform, $model, 0, 0, 0, false, "HTTP $code: $msg");
        if (class_exists('BPS_AI_Router')) {
            // 429s carry Retry-After; honoring it makes the cooldown match the
            // provider's own back-off expectation instead of a blind default.
            $retry_after = ($code === 429) ? (int) wp_remote_retrieve_header($response, 'retry-after') : 0;
            // Deterministic client errors (bad request/model/key, no balance) won't heal
            // in the default 300s - retrying every expiry just burns wall-clock. Cool
            // longer; a fixed key/model clears instantly via record_success on the next
            // successful call (cooling providers are still attempted last, not excluded).
            if (in_array($code, [400, 401, 402, 403, 404, 422], true)) {
                $retry_after = max($retry_after, 30 * MINUTE_IN_SECONDS);
            }
            BPS_AI_Router::record_failure($ai_platform, $retry_after);
        }
        return [];
    }

    $data = json_decode($raw_body, true);
    $text = '';
    $prompt_tokens = 0;
    $completion_tokens = 0;
    $gemini_grounded = false;
    // True only when the body parsed into the family's expected reply envelope. An
    // empty $text inside a real envelope is the MODEL producing nothing (strike-eligible
    // 'empty'); an empty $text without one (HTML challenge page, gateway junk, error
    // body) is a PROVIDER failure and must never strike.
    $envelope_ok = false;

    switch ($def['family']) {
        case 'gemini':
            // parts is a repeated field - grounded (google_search) responses routinely
            // split the answer across several text parts; reading only parts[0] silently
            // truncates. Thought-summary parts (thinking models) are skipped.
            // A safety-blocked prompt (promptFeedback.blockReason, no candidates) is a
            // valid envelope: the model refused THIS input - content evidence, not a
            // provider failure to cool down.
            $text = '';
            $envelope_ok = isset($data['candidates'][0]) || isset($data['promptFeedback']['blockReason']);
            foreach ((array) ($data['candidates'][0]['content']['parts'] ?? []) as $part) {
                if (!empty($part['thought'])) continue;
                if (isset($part['text'])) $text .= $part['text'];
            }
            $prompt_tokens = (int) ($data['usageMetadata']['promptTokenCount'] ?? 0);
            // Thinking tokens (2.5+/3.x) are billed at the output rate but reported
            // separately from candidatesTokenCount - on short SEO prompts they are often
            // the bulk of the bill.
            $completion_tokens = (int) ($data['usageMetadata']['candidatesTokenCount'] ?? 0)
                + (int) ($data['usageMetadata']['thoughtsTokenCount'] ?? 0);
            // groundingMetadata is only present when the model actually ran a search.
            $gemini_grounded = !empty($data['candidates'][0]['groundingMetadata']);
            break;
        case 'ollama':
            $envelope_ok = is_array($data) && array_key_exists('response', $data);
            $text = $data['response'] ?? '';
            $prompt_tokens = $data['prompt_eval_count'] ?? 0;
            $completion_tokens = $data['eval_count'] ?? 0;
            break;
        default: // openai family
            $envelope_ok = isset($data['choices'][0]);
            $text = $data['choices'][0]['message']['content'] ?? '';
            // Grounded Gemini-style multi-part answers don't exist here, but some
            // OpenAI-compatible providers return content as an array of parts.
            if (is_array($text)) {
                $joined = '';
                foreach ($text as $part) {
                    if (is_array($part) && ($part['type'] ?? '') === 'text') $joined .= (string) ($part['text'] ?? '');
                    elseif (is_string($part)) $joined .= $part;
                }
                $text = $joined;
            }
            $prompt_tokens = $data['usage']['prompt_tokens'] ?? 0;
            $completion_tokens = $data['usage']['completion_tokens'] ?? 0;
            break;
    }

    if (!is_string($text) || $text === '') {
        // HTTP < 400 but nothing usable. Three distinct cases: an in-body error - array
        // shape (OpenRouter 200-with-error) or bare string ({"error":"..."}: Ollama's
        // shape) - is a PROVIDER failure; a well-formed reply envelope with empty
        // content (reasoning models answering only in `reasoning`) is the MODEL
        // producing nothing - the only strike-eligible case; anything else (HTML from a
        // proxy/CDN, gateway junk) is a provider failure too. All three cool the
        // provider, which previously never happened here, so a sick provider kept
        // winning the first chain slot forever.
        $in_body = null;
        if (is_array($data) && isset($data['error'])) {
            if (is_string($data['error']) && $data['error'] !== '') {
                $in_body = $data['error'];
            } elseif (is_array($data['error'])) {
                $cand = $data['error']['message'] ?? $data['error']['code'] ?? null;
                if (is_string($cand) && $cand !== '') $in_body = $cand;
            }
        }
        if ($in_body !== null) {
            bps_ai_note_error($ai_platform, $in_body);
        } elseif ($envelope_ok) {
            bps_ai_note_error($ai_platform, __('empty completion', 'binaryph-ai-seo'));
            bps_ai_note_empty_completion();
        } else {
            bps_ai_note_error($ai_platform, __('unparseable response', 'binaryph-ai-seo'));
        }
        bps_log_ai_call($ai_platform, $model, $prompt_tokens, $completion_tokens, 0, false, bps_ai_last_call_errors()[(string) $ai_platform] ?? '');
        if (class_exists('BPS_AI_Router')) BPS_AI_Router::record_failure($ai_platform);
        return [];
    }

    $cost = bps_estimate_cost($ai_platform, $model, $prompt_tokens, $completion_tokens);
    // The OpenRouter web plugin bills ~$0.005 per request even on ':free' models  - 
    // without this surcharge the monthly budget gate could never see that spend.
    if ($native_kind === 'openrouter_plugin') $cost += 0.5;
    // Gemini Google Search grounding bills per grounded request on the paid tier
    // (~$35 / 1k requests) on top of tokens. Only counted when the response shows a
    // search actually ran; filterable for free-tier / free-quota users.
    if ($native_kind === 'gemini_tool' && $gemini_grounded) {
        $cost += (float) apply_filters('bps_gemini_grounding_cents', 3.5, $model);
    }
    bps_log_ai_call($ai_platform, $model, $prompt_tokens, $completion_tokens, $cost, true);
    if (class_exists('BPS_AI_Router')) BPS_AI_Router::record_success($ai_platform);

    return [$text];
}

/**
 * @param int $timeout
 * @param mixed $url
 * @return mixed
 */
function bps_fetch_image_base64($url, $timeout = 15) {
    // Memoized per request: a failover chain calls this once per provider for the SAME
    // image; re-downloading (especially a failing URL at full timeout) multiplied the
    // cost by the chain length. Failures (null, a few bytes) are kept for the whole
    // request; only the LAST successful payload is retained - chains run serially over
    // one image URL, and keeping every multi-MB base64 body would OOM an AI alt cron
    // run that walks dozens of images in one PHP request.
    static $memo = [];
    static $last_success_url = null;
    if (array_key_exists($url, $memo)) return $memo[$url];

    $max_bytes = 5 * MB_IN_BYTES; // inline-payload ceiling (Gemini/Cerebras reject huge bodies)
    $r = wp_remote_get($url, ['timeout' => max(3, (int) $timeout), 'limit_response_size' => $max_bytes]);
    if (is_wp_error($r) || wp_remote_retrieve_response_code($r) >= 400) return $memo[$url] = null;
    $body = wp_remote_retrieve_body($r);
    // >= max also rejects bodies truncated by limit_response_size - a partial image
    // would base64 into a corrupt payload the provider 400s on.
    if (!$body || strlen($body) >= $max_bytes) return $memo[$url] = null;
    // Header values are case-insensitive (RFC 9110); lowercase both for the image/*
    // check and for the data URI / Gemini mime_type built from this value.
    $mime = wp_remote_retrieve_header($r, 'content-type') ?: 'image/jpeg';
    if (is_array($mime)) $mime = (string) reset($mime);
    $mime = strtolower(trim(strtok($mime, ';'))); // "; charset=..." is invalid inside a data URI / Gemini mime_type
    // Hotlink-protection 403s and soft-404s return HTML with a 200 - not an image.
    if (strpos($mime, 'image/') !== 0) return $memo[$url] = null;
    if ($last_success_url !== null && $last_success_url !== $url) {
        unset($memo[$last_success_url]);
    }
    $last_success_url = $url;
    return $memo[$url] = ['mime' => $mime, 'data' => base64_encode($body)];
}

/**
 * Static price table (cents per 1k tokens). Sources: provider docs (paid tier, <=200k
 * context) as of 2026; free providers = 0. Conservative estimates; user can override
 * via filter.
 *
 * Model keys are matched exactly first, then as the LONGEST key that prefixes the model
 * id - so dated/preview/-latest variants ("gemini-2.5-flash-preview-09-2025",
 * "gemini-2.5-flash-lite-latest") price like their family instead of the default.
 * @param mixed $model
 * @param mixed $provider
 * @return mixed
 */
function bps_price_per_1k($provider, $model) {
    $flash = ['in' => 0.03, 'out' => 0.25];   // gemini 2.5 flash: $0.30 / $2.50 per 1M
    $table = [
        'gemini'    => [
            'gemini-2.5-flash-lite'    => ['in' => 0.01, 'out' => 0.04],
            'gemini-2.5-flash'         => $flash,
            'gemini-2.5-pro'           => ['in' => 0.125, 'out' => 1.0],
            'gemini-2.0-flash-lite'    => ['in' => 0.0075, 'out' => 0.03],
            'gemini-2.0-flash'         => ['in' => 0.01, 'out' => 0.04],
            // Stable aliases track the current generation - price them like 2.5.
            'gemini-flash-lite-latest' => ['in' => 0.01, 'out' => 0.04],
            'gemini-flash-latest'      => $flash,
            'gemini-pro-latest'        => ['in' => 0.125, 'out' => 1.0],
            // 3.x: no firm table here - treat as 2.5 flash so the budget gate still counts it.
            'gemini-3'                 => $flash,
            'gemma'                    => ['in' => 0, 'out' => 0], // Gemma on the Gemini API is free
            'default'                  => $flash,
        ],
        'grok'      => ['default' => ['in' => 0.20, 'out' => 1.50]],
        'openrouter' => ['default' => ['in' => 0.05, 'out' => 0.10]],
        // Pollinations is paid-tier as of 2025 (`enter.pollinations.ai`); leaving this at
        // zero meant the monthly budget cap could never trip on Pollinations usage.
        // Conservative ballpark - users can override via the `bps_price_per_1k` filter.
        'pollinations' => ['default' => ['in' => 0.05, 'out' => 0.10]],
        // Groq/Cerebras/Mistral all have genuinely free rate-limited tiers, which is the
        // configuration this plugin targets - the budget gate shouldn't count them.
        // Users on paid plans can override via the filter below.
        'groq'      => ['default' => ['in' => 0, 'out' => 0]],
        'cerebras'  => ['default' => ['in' => 0, 'out' => 0]],
        'mistral'   => ['default' => ['in' => 0, 'out' => 0]],
        'ollama'    => ['default' => ['in' => 0, 'out' => 0]],
        'openwebui' => ['default' => ['in' => 0, 'out' => 0]],
    ];
    $row = $table[$provider]['default'] ?? ['in' => 0, 'out' => 0];
    $mid = strtolower(preg_replace('#^models/#', '', (string) $model));
    if (!empty($table[$provider][$mid])) {
        $row = $table[$provider][$mid];
    } elseif (!empty($table[$provider])) {
        $best = '';
        foreach (array_keys($table[$provider]) as $key) {
            $key = (string) $key;
            if ($key === 'default' || strlen($key) <= strlen($best)) continue;
            if (strpos($mid, $key) === 0) $best = $key;
        }
        if ($best !== '') $row = $table[$provider][$best];
    }
    // Free ':free' OpenRouter variants cost nothing regardless of the provider default.
    if ($provider === 'openrouter' && substr((string) $model, -5) === ':free') {
        $row = ['in' => 0, 'out' => 0];
    }
    return apply_filters('bps_price_per_1k', $row, $provider, $model);
}

/**
 * @param mixed $completion_tokens
 * @param mixed $model
 * @param mixed $prompt_tokens
 * @param mixed $provider
 */
function bps_estimate_cost($provider, $model, $prompt_tokens, $completion_tokens): float {
    $rate = bps_price_per_1k($provider, $model);
    $cents = (($prompt_tokens / 1000) * $rate['in']) + (($completion_tokens / 1000) * $rate['out']);
    return round($cents, 4);
}

/**
 * @param int|float $cents
 * @param mixed $ct
 * @param mixed $model
 * @param mixed $provider
 * @param mixed $pt
 * @param bool $success
 * @param string $error Why a failed call failed (shown on the Audit Log page).
 */
function bps_log_ai_call($provider, $model, $pt, $ct, $cents, $success, $error = ''): void {
    // Cost-accounting MUST persist regardless of the audit-log toggle: `bps_within_budget`
    // sums this same table to enforce the monthly cap. Earlier versions short-circuited
    // here when audit-log was off, which silently turned off the budget gate.
    global $wpdb;
    $table = $wpdb->prefix . 'bps_ai_calls';
    $row = [
        'provider' => $provider,
        'model' => (string) $model,
        'prompt_tokens' => (int) $pt,
        'completion_tokens' => (int) $ct,
        'est_cost_cents' => (float) $cents,
        'success' => $success ? 1 : 0,
        'created_at' => current_time('mysql'),
    ];
    // The error column arrives with the 3.1.2 table upgrade. Until that upgrade has run on
    // this site, naming the column would fail the whole insert, and the budget gate above
    // would stop seeing spend.
    if (!$success && (string) $error !== '' && version_compare((string) get_option('bps_db_version', '0'), '3.1.2', '>=')) {
        $row['error'] = bps_ai_error_for_log($error);
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->insert($table, $row);
}

/**
 * A failure reason as it is stored: one line, at most 190 characters, with anything that
 * looks like a key or token removed (providers sometimes echo part of the key back).
 * @param mixed $error
 */
function bps_ai_error_for_log($error): string {
    $text = (string) preg_replace('/\s+/', ' ', wp_strip_all_tags((string) $error));
    // A long unbroken run of letters and digits (24+, with at least one digit) is a key or
    // token. Hyphens end a run on purpose: model ids such as
    // "deepseek-r1-0528-qwen3-8b" are long too, and the reason must keep them readable.
    $text = (string) preg_replace('/(?=[A-Za-z0-9_]*\d)[A-Za-z0-9_]{24,}/', '[hidden]', $text);
    $text = trim($text);
    return function_exists('mb_substr') ? mb_substr($text, 0, 190) : substr($text, 0, 190);
}
