<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

function binaryph_ai_seo_get_focus_keywords($title, $ai_platform = null, $opts = []) {
    $title = bps_strip_for_prompt($title);
    $locale_hint = bps_locale_hint();
    $prompt = sprintf(
        "Analyze this title and return ONE short SEO focus keyword (a single contiguous phrase, 1-5 words, taken from the title in original word order). Return ONLY the keyword. No quotes, no labels, no explanation.%s\n\nTitle: %s",
        $locale_hint, $title
    );
    return bps_clamp_ai_length(bps_call_ai($prompt, $ai_platform, $opts), 80);
}

function binaryph_ai_seo_get_meta_description($title, $keyword, $ai_platform = null, $opts = []) {
    $title = bps_strip_for_prompt($title);
    $keyword = bps_strip_for_prompt($keyword);
    $locale_hint = bps_locale_hint();
    $prompt = sprintf(
        "Write a compelling meta description for an article titled \"%s\". Naturally include the keyword \"%s\". Maximum 155 characters. Return ONLY the description text. No quotes, no labels.%s",
        $title, $keyword, $locale_hint
    );
    return bps_clamp_ai_length(bps_call_ai($prompt, $ai_platform, $opts), 160);
}

function bps_get_seo_title($title, $keyword, $ai_platform = null, $opts = []) {
    $title = bps_strip_for_prompt($title);
    $keyword = bps_strip_for_prompt($keyword);
    $locale_hint = bps_locale_hint();
    $prompt = sprintf(
        "Write a click-worthy SEO title for an article currently titled \"%s\" with focus keyword \"%s\". Maximum 60 characters. Include the keyword near the start. Return ONLY the title text.%s",
        $title, $keyword, $locale_hint
    );
    return bps_clamp_ai_length(bps_call_ai($prompt, $ai_platform, $opts), 70);
}

/**
 * Defensive length clamp for AI output. Prompts ask for 155/60-char maximums but models
 * routinely overrun; an over-long snippet gets truncated mid-word by Google anyway, so
 * trim at a word boundary near the limit instead of persisting the overrun.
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
    return rtrim($cut, " .,;:-—…");
}

function bps_get_image_alt($context, $image_url = '', $ai_platform = null) {
    $context = bps_strip_for_prompt($context);
    $image_url = $image_url ? esc_url_raw($image_url) : '';
    if ($image_url && !preg_match('#^https?://#i', $image_url)) $image_url = '';
    $prompt = sprintf("Describe this image in 5-12 plain words for an HTML alt attribute. No quotes, no labels. Context: %s", $context);
    return bps_call_ai($prompt, $ai_platform, ['image_url' => $image_url]);
}

function bps_locale_hint() {
    if (get_option('bps_locale_aware_prompts', '1') !== '1') return '';
    $locale = get_locale();
    if (!$locale || $locale === 'en_US' || $locale === 'en_GB') return '';
    return " Respond in language: $locale.";
}

/**
 * High-level AI dispatch with: cache, budget gate, fallback chain, response cleanup.
 * Returns string (cleaned) or '' on hard failure.
 */
function bps_call_ai($prompt, $platform = null, $opts = []) {
    $cache_key = 'bps_ai_' . md5($prompt . '|' . ($opts['image_url'] ?? ''));
    // opts.fresh bypasses the read side of the cache — used by the interactive
    // "Regenerate" buttons, where clicking again means "give me a DIFFERENT take",
    // not the same cached line for the next hour. The result is still written back.
    if (empty($opts['fresh'])) {
        $cached = get_transient($cache_key);
        if ($cached !== false) return $cached;
    }

    if (!bps_within_budget()) {
        bps_remember_admin_notice(__('Monthly AI budget reached. Generation paused.', 'binaryph-ai-seo'), 'warning');
        return '';
    }

    $chain = bps_provider_chain($platform);
    $last_err = '';

    foreach ($chain as $p) {
        $result = binaryph_ai_seo_execute_api_call($prompt, $p, $opts);
        if (!empty($result) && !empty($result[0])) {
            $clean = bps_clean_ai_response($result[0]);
            if ($clean !== '') {
                set_transient($cache_key, $clean, HOUR_IN_SECONDS);
                return $clean;
            }
        }
        $last_err = "Empty response from $p";
    }

    /* translators: %s: error message returned by the last AI provider attempted */
    bps_remember_admin_notice(sprintf(__('AI generation failed across all providers. Last error: %s', 'binaryph-ai-seo'), $last_err), 'error');
    return '';
}

function bps_provider_chain($preferred = null) {
    $chain_str = (string) get_option('bps_fallback_chain', 'pollinations,openrouter,gemini');
    $chain = array_values(array_filter(array_map('trim', explode(',', $chain_str))));
    if ($preferred) array_unshift($chain, $preferred);
    return array_values(array_unique($chain));
}

/**
 * True when at least one provider that the user might actually use is configured.
 * Considers (in order): the user's chosen default AI, every provider in the fallback chain,
 * and every known provider with a saved key. Ollama counts as configured because it is local.
 */
function bps_has_any_provider_configured() {
    $candidates = [];

    $default = (string) get_option('bps_default_ai', '');
    if ($default !== '') $candidates[] = $default;

    foreach (bps_provider_chain() as $p) {
        if (!in_array($p, $candidates, true)) $candidates[] = $p;
    }

    // Final sweep across every known provider so a user who configured (e.g.) Grok but
    // didn't add it to default-or-chain still counts as configured.
    foreach (['pollinations', 'gemini', 'openrouter', 'grok', 'ollama', 'openwebui'] as $p) {
        if (!in_array($p, $candidates, true)) $candidates[] = $p;
    }

    foreach ($candidates as $p) {
        if ($p === 'ollama' && $p === $default) return true; // user explicitly chose local
        if ($p === 'ollama') continue; // don't auto-claim ollama unless user picked it

        $stored = get_option("bps_{$p}_api_key", '');
        if (!$stored) $stored = get_option("binaryph_ai_seo_{$p}_api_key", '');
        // A stored key only counts if it's usable: an encrypted blob that no
        // longer decrypts (salt rotation, migrated DB) would otherwise make the
        // dashboard AI toggles claim a provider exists while every call fails.
        if ($stored && (BPS_Crypto::decrypt($stored) !== '' || !BPS_Crypto::is_encrypted($stored))) return true;
    }
    return false;
}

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

function bps_remember_admin_notice($msg, $type = 'info') {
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
    // cron job, or zero site traffic) — tell the user instead of silently doing nothing.
    if (get_option('bps_schedule_enabled', '0') === '1' && BPS_Capabilities::user_can()) {
        $next = wp_next_scheduled('binaryph_ai_seo_cron_hook');
        if ($next && (time() - $next) > 6 * HOUR_IN_SECONDS) {
            echo '<div class="notice notice-warning"><p><strong>' . esc_html__('[BinaryPH AI SEO] Scheduled automation appears stalled.', 'binaryph-ai-seo') . '</strong> ';
            /* translators: %d: number of hours the scheduled run is overdue */
            echo esc_html(sprintf(__('The daily run is %d+ hours overdue, which usually means WP-Cron is not firing on this host.', 'binaryph-ai-seo'), (int) floor((time() - $next) / HOUR_IN_SECONDS))) . ' ';
            if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
                echo esc_html__('DISABLE_WP_CRON is set — add a real cron job that requests wp-cron.php every few minutes.', 'binaryph-ai-seo');
            } else {
                echo esc_html__('Low-traffic sites may need a real cron job that requests wp-cron.php every few minutes.', 'binaryph-ai-seo');
            }
            echo '</p></div>';
        }
    }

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
 * Low-level provider call. Returns ['raw text'] on success, [] on failure.
 */
function binaryph_ai_seo_execute_api_call($prompt, $ai_platform, $opts = []) {
    $api_key_raw = get_option("bps_{$ai_platform}_api_key", '');
    if (!$api_key_raw) {
        // Backward compat with v1.x option names
        $api_key_raw = get_option("binaryph_ai_seo_{$ai_platform}_api_key", '');
    }
    $api_key = $api_key_raw ? BPS_Crypto::decrypt($api_key_raw) : '';
    // decrypt() returns non-prefixed values unchanged, so a falsy result for a
    // non-empty raw value can only mean an encrypted blob that failed to open
    // (salt rotation, migrated DB). Sending that ciphertext as the Bearer token
    // would produce a misleading "provider rejected your key" — treat it as a
    // missing key instead; decrypt() has flagged the undecryptable-keys notice.
    if (!$api_key && $api_key_raw && !BPS_Crypto::is_encrypted($api_key_raw)) {
        $api_key = $api_key_raw; // legacy plaintext
    }

    // Ollama runs locally and needs no key. Every other provider requires one.
    // Only surface the admin notice when this provider was the *primary* — fallback-chain
    // skips for missing keys are an expected/healthy state and shouldn't spam the UI.
    if (empty($api_key) && $ai_platform !== 'ollama') {
        $primary_provider = get_option('bps_default_ai', 'pollinations');
        if ($ai_platform === $primary_provider) {
            bps_remember_admin_notice(sprintf(
                /* translators: %s: name of the AI provider (e.g. "gemini", "openrouter") */
                __('No API key set for %s. Add one in Settings → AI Providers.', 'binaryph-ai-seo'),
                $ai_platform
            ), 'warning');
        }
        return [];
    }

    // The user-set custom model only applies to their PRIMARY provider. When the fallback chain
    // routes a request to a different provider (e.g. Gemini → OpenRouter), pass empty so each
    // provider's own default model kicks in — otherwise the secondary provider would be sent a
    // model name it doesn't recognise and the whole chain would fail.
    $primary_provider = get_option('bps_default_ai', 'pollinations');
    $ai_model = ($ai_platform === $primary_provider) ? get_option('bps_ai_model', '') : '';
    $endpoint = '';
    $headers = ['Content-Type' => 'application/json'];
    $body = '';
    $image_url = $opts['image_url'] ?? '';

    switch ($ai_platform) {
        case 'grok':
            $model = $ai_model ?: 'grok-3-latest';
            $endpoint = 'https://api.x.ai/v1/chat/completions';
            $headers['Authorization'] = "Bearer $api_key";
            $body = wp_json_encode(['model' => $model, 'messages' => [['role' => 'user', 'content' => $prompt]]]);
            break;

        case 'gemini':
            $model = $ai_model ?: 'gemini-2.0-flash';
            // FIX C1: Gemini requires ?key=... query string, NOT Bearer auth.
            $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . rawurlencode($api_key);
            $parts = [['text' => $prompt]];
            if ($image_url && ($img_data = bps_fetch_image_base64($image_url))) {
                $parts[] = ['inline_data' => ['mime_type' => $img_data['mime'], 'data' => $img_data['data']]];
            }
            $body = wp_json_encode(['contents' => [['parts' => $parts]]]);
            break;

        case 'openrouter':
            $model = $ai_model ?: 'deepseek/deepseek-r1-0528-qwen3-8b:free';
            $endpoint = 'https://openrouter.ai/api/v1/chat/completions';
            $headers['Authorization'] = "Bearer $api_key";
            $headers['HTTP-Referer'] = home_url('/');
            $headers['X-Title'] = get_bloginfo('name');
            $content = $image_url
                ? [['type' => 'text', 'text' => $prompt], ['type' => 'image_url', 'image_url' => ['url' => $image_url]]]
                : $prompt;
            $body = wp_json_encode(['model' => $model, 'messages' => [['role' => 'user', 'content' => $content]]]);
            break;

        case 'pollinations':
            // Per https://gen.pollinations.ai/docs — base is gen.pollinations.ai, OpenAI-compatible chat at /v1/chat/completions.
            // All generation now requires a key from https://enter.pollinations.ai (sk_ for server-side, pk_ for client).
            $model = $ai_model ?: 'openai-fast';
            $endpoint = 'https://gen.pollinations.ai/v1/chat/completions';
            if ($api_key) $headers['Authorization'] = "Bearer $api_key";
            $content = $image_url
                ? [['type' => 'text', 'text' => $prompt], ['type' => 'image_url', 'image_url' => ['url' => $image_url]]]
                : $prompt;
            $body = wp_json_encode(['model' => $model, 'messages' => [['role' => 'user', 'content' => $content]]]);
            break;

        case 'ollama':
            $model = $ai_model ?: 'llama2';
            $endpoint = 'http://localhost:11434/api/generate';
            $payload = ['model' => $model, 'prompt' => $prompt, 'stream' => false];
            if ($image_url && ($img_data = bps_fetch_image_base64($image_url))) {
                $payload['images'] = [$img_data['data']];
            }
            $body = wp_json_encode($payload);
            break;

        case 'openwebui':
            $instance_url = get_option('bps_openwebui_instance_url', get_option('binaryph_ai_seo_openwebui_instance_url', ''));
            if (empty($instance_url)) return [];
            $model = $ai_model ?: 'llama3.1';
            $endpoint = rtrim($instance_url, '/') . '/api/chat/completions';
            $headers['Authorization'] = "Bearer $api_key";
            $body = wp_json_encode(['model' => $model, 'messages' => [['role' => 'user', 'content' => $prompt]]]);
            break;

        default:
            return [];
    }

    $start = microtime(true);
    $response = wp_remote_post($endpoint, [
        'headers' => $headers,
        'body'    => $body,
        'timeout' => 30,
    ]);
    $duration = microtime(true) - $start;

    if (is_wp_error($response)) {
        $msg = $response->get_error_message();
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log("[binaryph-ai-seo] {$ai_platform} request failed: $msg"); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
        bps_remember_admin_notice("$ai_platform: $msg", 'error');
        bps_log_ai_call($ai_platform, $ai_model ?? '', 0, 0, 0, false);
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
            $msg = sprintf(__('%1$s rejected the API key (%2$s). Check Settings → AI Providers.', 'binaryph-ai-seo'), $ai_platform, $msg);
        } elseif ($code === 402) {
            /* translators: %s: AI provider name */
            $msg = sprintf(__('%s reports insufficient balance. Top up at the provider dashboard.', 'binaryph-ai-seo'), $ai_platform);
        } else {
            /* translators: 1: AI provider name; 2: detailed error message returned by the provider */
            $msg = sprintf(__('%1$s error: %2$s', 'binaryph-ai-seo'), $ai_platform, $msg);
        }
        bps_remember_admin_notice($msg, 'error');
        bps_log_ai_call($ai_platform, $ai_model ?? '', 0, 0, 0, false);
        return [];
    }

    $data = json_decode($raw_body, true);
    $text = '';
    $prompt_tokens = 0;
    $completion_tokens = 0;

    switch ($ai_platform) {
        case 'grok':
        case 'openwebui':
        case 'openrouter':
        case 'pollinations':
            $text = $data['choices'][0]['message']['content'] ?? '';
            $prompt_tokens = $data['usage']['prompt_tokens'] ?? 0;
            $completion_tokens = $data['usage']['completion_tokens'] ?? 0;
            break;
        case 'gemini':
            $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
            $prompt_tokens = $data['usageMetadata']['promptTokenCount'] ?? 0;
            $completion_tokens = $data['usageMetadata']['candidatesTokenCount'] ?? 0;
            break;
        case 'ollama':
            $text = $data['response'] ?? '';
            $prompt_tokens = $data['prompt_eval_count'] ?? 0;
            $completion_tokens = $data['eval_count'] ?? 0;
            break;
    }

    if ($text === '') {
        bps_log_ai_call($ai_platform, $ai_model ?? '', $prompt_tokens, $completion_tokens, 0, false);
        return [];
    }

    $cost = bps_estimate_cost($ai_platform, $ai_model ?? '', $prompt_tokens, $completion_tokens);
    bps_log_ai_call($ai_platform, $ai_model ?? '', $prompt_tokens, $completion_tokens, $cost, true);

    return [$text];
}

function bps_fetch_image_base64($url) {
    $r = wp_remote_get($url, ['timeout' => 15]);
    if (is_wp_error($r)) return null;
    $body = wp_remote_retrieve_body($r);
    if (!$body) return null;
    $mime = wp_remote_retrieve_header($r, 'content-type') ?: 'image/jpeg';
    return ['mime' => $mime, 'data' => base64_encode($body)];
}

/**
 * Static price table (cents per 1k tokens). Sources: provider docs as of late 2025; free providers = 0.
 * Conservative estimates; user can override via filter.
 */
function bps_price_per_1k($provider, $model) {
    $table = [
        'gemini'    => ['gemini-2.0-flash' => ['in' => 0.0075, 'out' => 0.030], 'default' => ['in' => 0.05, 'out' => 0.15]],
        'grok'      => ['default' => ['in' => 0.20, 'out' => 1.50]],
        'openrouter' => ['default' => ['in' => 0.05, 'out' => 0.10]],
        // Pollinations is paid-tier as of 2025 (`enter.pollinations.ai`); leaving this at
        // zero meant the monthly budget cap could never trip on Pollinations usage.
        // Conservative ballpark — users can override via the `bps_price_per_1k` filter.
        'pollinations' => ['default' => ['in' => 0.05, 'out' => 0.10]],
        'ollama'    => ['default' => ['in' => 0, 'out' => 0]],
        'openwebui' => ['default' => ['in' => 0, 'out' => 0]],
    ];
    $row = $table[$provider]['default'] ?? ['in' => 0, 'out' => 0];
    if (!empty($table[$provider][$model])) $row = $table[$provider][$model];
    return apply_filters('bps_price_per_1k', $row, $provider, $model);
}

function bps_estimate_cost($provider, $model, $prompt_tokens, $completion_tokens) {
    $rate = bps_price_per_1k($provider, $model);
    $cents = (($prompt_tokens / 1000) * $rate['in']) + (($completion_tokens / 1000) * $rate['out']);
    return round($cents, 4);
}

function bps_log_ai_call($provider, $model, $pt, $ct, $cents, $success) {
    // Cost-accounting MUST persist regardless of the audit-log toggle: `bps_within_budget`
    // sums this same table to enforce the monthly cap. Earlier versions short-circuited
    // here when audit-log was off, which silently turned off the budget gate.
    global $wpdb;
    $table = $wpdb->prefix . 'bps_ai_calls';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->insert($table, [
        'provider' => $provider,
        'model' => (string) $model,
        'prompt_tokens' => (int) $pt,
        'completion_tokens' => (int) $ct,
        'est_cost_cents' => (float) $cents,
        'success' => $success ? 1 : 0,
        'created_at' => current_time('mysql'),
    ]);
}

