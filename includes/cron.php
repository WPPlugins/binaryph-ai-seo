<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

add_action('binaryph_ai_seo_cron_hook', 'bps_cron_handler');
function bps_cron_handler() {
    if (get_option('bps_schedule_enabled', '0') !== '1') return;
    bps_run_automation('cron');
}

// Triggered ~60s after the user picks any AI feature on the dashboard. Same handler as the
// recurring event so the user sees AI work begin within a minute instead of waiting until 03:00.
add_action('bps_optimize_first_run', 'bps_cron_first_run_handler');
function bps_cron_first_run_handler() {
    // Only do the work when AI is actually wanted; otherwise bail silently.
    if (!class_exists('BPS_Optimizer')) return;
    $features = BPS_Optimizer::resolve_features();
    if (!BPS_Optimizer::has_ai_feature($features)) return;
    bps_run_automation('first_run');
}

/**
 * Manual run wrapper (called from Settings → Schedule "Run Now" form).
 * Caller is responsible for nonce + capability checks.
 */
function bps_run_automation_manual() {
    bps_run_automation('manual');
}

/**
 * Worker. Honors a transient lock to prevent overlapping runs.
 *
 * @param string $context cron|manual|optimizer
 * @return array{processed:int, calls:int, score_before:int, score_after:int}
 */
function bps_run_automation($context = 'cron') {
    global $wpdb;
    // Atomic claim — add_option() relies on the UNIQUE option_name index for the no-lock case;
    // the stale-lock path uses a compare-and-swap UPDATE so a second worker that read the same
    // stale timestamp can't blindly overwrite a successor's fresh lock. Locks older than 5 min
    // (from a hard crash that skipped the shutdown handler) are forcibly reclaimed.
    $lock_max_age = 5 * MINUTE_IN_SECONDS;
    $existing_lock = (int) get_option('bps_cron_lock', 0);
    if ($existing_lock > 0) {
        if ((time() - $existing_lock) < $lock_max_age) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('[binaryph-ai-seo] cron run skipped — lock held'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            }
            return ['processed' => 0, 'calls' => 0, 'score_before' => 0, 'score_after' => 0];
        }
        // Stale — compare-and-swap so only one worker reclaiming the same stale timestamp wins.
        $lock_time = time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'bps_cron_lock' AND option_value = %s",
            $lock_time,
            $existing_lock
        ));
        if (!$updated) {
            return ['processed' => 0, 'calls' => 0, 'score_before' => 0, 'score_after' => 0];
        }
        wp_cache_delete('bps_cron_lock', 'options');
    } else {
        $lock_time = time();
        if (!add_option('bps_cron_lock', $lock_time, '', 'no')) {
            // Another worker won the race in the brief window between our check and our add.
            return ['processed' => 0, 'calls' => 0, 'score_before' => 0, 'score_after' => 0];
        }
    }

    // Release on shutdown so a fatal mid-run still clears the lock. Compare the timestamp
    // so we only delete our own lock — if ours went stale (>5min) and another worker took
    // over with a fresh lock, we mustn't clobber theirs.
    register_shutdown_function(function () use ($lock_time) {
        if ((int) get_option('bps_cron_lock', 0) === $lock_time) {
            delete_option('bps_cron_lock');
        }
    });

    // Cron worker iterates posts and calls external APIs; bumping the time limit avoids partial runs on shared hosts.
    @set_time_limit(120); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged

    $score_before = class_exists('BPS_Score') ? BPS_Score::compute() : 0;
    $processed = 0;
    $calls = 0;

    $platform = get_option('bps_default_ai', 'pollinations');
    $delay = 5;
    $max_per_run = max(1, (int) get_option('bps_max_api_calls_per_run', 10));

    // Per-feature mode map (focus_kw / meta_desc / image_alt / orphans → 'heuristic'|'ai'|'off').
    // The cron's job is to do the AI work that the inline optimizer deferred. It also still
    // does heuristic fills for posts that have appeared since the last inline run (new content).
    $features = class_exists('BPS_Optimizer') ? BPS_Optimizer::resolve_features() : [
        'focus_kw' => 'heuristic', 'meta_desc' => 'heuristic', 'seo_title' => 'heuristic',
        'image_alt' => 'heuristic', 'orphans' => 'off',
    ];

    // The cap is now strictly the AI-call budget — heuristic touches are cheap (no
    // external request) and shouldn't eat into the AI quota the user paid for. Items
    // touched only by heuristic counters bump `$items_done` for telemetry but are
    // capped separately at a generous heuristic ceiling.
    $items_done = 0;
    $heuristic_cap = max($max_per_run, 200); // generous; heuristic is cheap

    $kw_mode    = $features['focus_kw']  ?? 'off';
    $desc_mode  = $features['meta_desc'] ?? 'off';
    $title_mode = $features['seo_title'] ?? 'off';
    $alt_mode   = $features['image_alt'] ?? 'off';
    $orphan_ai  = ($features['orphans']  ?? 'off') === 'ai';

    $any_heuristic = ($kw_mode === 'heuristic' || $desc_mode === 'heuristic' || $title_mode === 'heuristic' || $alt_mode === 'heuristic');

    // Reserve a slice of the AI budget for orphans when the user explicitly opted in for
    // orphan AI. Without this, post-feature AI calls (kw/desc/title/alt) consume the full
    // cap and the orphan AI loop runs with budget=0 — orphans starve until every post is
    // fully filled, which can take weeks. Reservation = ~25% of cap, min 2 calls, never
    // more than half the cap so post features still make meaningful progress.
    $post_ai_cap = $max_per_run;
    if ($orphan_ai) {
        $reserve = max(2, (int) ceil($max_per_run * 0.25));
        $reserve = min($reserve, max(1, (int) floor($max_per_run / 2)));
        $post_ai_cap = max(1, $max_per_run - $reserve);
    }

    if ($kw_mode !== 'off' || $desc_mode !== 'off' || $title_mode !== 'off' || $alt_mode !== 'off') {

        $post_types = ['post', 'page'];
        if (class_exists('WooCommerce')) $post_types[] = 'product';

        foreach ($post_types as $post_type) {
            // Stop when AI cap is exhausted AND nothing else is heuristic-mode.
            if ($calls >= $post_ai_cap && !$any_heuristic) break;
            if ($items_done >= $heuristic_cap) break;

            $posts = binaryph_ai_seo_get_posts_without_keywords($post_type, false, true);
            foreach ($posts as $post) {
                if ($items_done >= $heuristic_cap) break 2;
                if ($calls >= $post_ai_cap && !$any_heuristic) break 2;

                $title = get_the_title($post->ID);
                $keyword = binaryph_ai_seo_get_existing_keyword($post->ID);
                $desc = binaryph_ai_seo_get_existing_description($post->ID);
                $thumb_id = get_post_thumbnail_id($post->ID);
                $alt = $thumb_id ? get_post_meta($thumb_id, '_wp_attachment_image_alt', true) : 'N/A';
                $touched = false;
                $did_ai_call = false;

                if (empty($keyword) && $kw_mode !== 'off') {
                    if ($kw_mode === 'ai' && $calls < $post_ai_cap) {
                        $keyword = binaryph_ai_seo_get_focus_keywords($title, $platform);
                        $calls++; $did_ai_call = true;
                    } elseif ($kw_mode === 'heuristic') {
                        $keyword = BPS_Optimizer::heuristic_focus_kw($title);
                    }
                    if ($keyword !== '') {
                        bps_set_field($post->ID, 'focus_kw', $keyword, $context);
                        $touched = true;
                    }
                }

                if (empty($desc) && $desc_mode !== 'off') {
                    if ($desc_mode === 'ai' && !empty($keyword) && $calls < $post_ai_cap) {
                        if ($did_ai_call) sleep($delay);
                        $desc = binaryph_ai_seo_get_meta_description($title, $keyword, $platform);
                        $calls++; $did_ai_call = true;
                    } elseif ($desc_mode === 'heuristic') {
                        $desc = BPS_Optimizer::heuristic_meta_desc($post->ID);
                    }
                    if ($desc !== '') {
                        bps_set_field($post->ID, 'meta_desc', $desc, $context);
                        $touched = true;
                    }
                }

                // SEO title: explicit fill (so the score gives credit + the front-end uses our value
                // instead of falling back to WP's default). Heuristic appends the brand and clamps
                // to 60 chars; AI rewrites for click-through.
                $existing_title = bps_get_field($post->ID, 'seo_title');
                if ($existing_title === '' && $title_mode !== 'off') {
                    $st = '';
                    if ($title_mode === 'ai' && !empty($keyword) && $calls < $post_ai_cap) {
                        if ($did_ai_call) sleep($delay);
                        $st = bps_get_seo_title($title, $keyword, $platform);
                        $calls++; $did_ai_call = true;
                    } elseif ($title_mode === 'heuristic') {
                        $st = BPS_Optimizer::heuristic_seo_title($post->ID, $title);
                    }
                    if ($st !== '') {
                        bps_set_field($post->ID, 'seo_title', $st, $context);
                        $touched = true;
                    }
                }

                // Image alt: copy keyword (or title) into the featured image when it lacks alt text.
                // Honor dry-run by writing to shadow meta instead of the live alt key.
                if ($alt_mode !== 'off' && $thumb_id && empty($alt)) {
                    $alt_value = $keyword ?: $title;
                    if ($alt_value !== '') {
                        $alt_clean = sanitize_text_field($alt_value);
                        if (get_option('bps_dry_run_mode', '0') === '1') {
                            update_post_meta($thumb_id, '_bps_proposed_image_alt', $alt_clean);
                        } else {
                            update_post_meta($thumb_id, '_wp_attachment_image_alt', $alt_clean);
                            BPS_Audit_Logger::log($thumb_id, 'image_alt', '', $alt_clean, $context);
                        }
                        $touched = true;
                    }
                }

                if ($touched) {
                    $processed++;
                    $items_done++;
                }

                if ($did_ai_call && $calls < $max_per_run) sleep($delay);
            }
        }
    }

    // ---- Orphans ----
    // Cache up to N orphan suggestion sets per run. The orphans tab reads `_bps_orphan_suggestions`
    // post meta on render, so a few daily runs warm the whole site over a week.
    $orphan_mode = $features['orphans'] ?? 'off';
    if ($orphan_mode !== 'off' && class_exists('BPS_Orphan_Detector')) {
        $orphans = BPS_Orphan_Detector::find(2000);
        // Use the actual remaining AI budget for AI mode; if exhausted, do nothing this run.
        $orphan_budget = ($orphan_mode === 'ai')
            ? max(0, $max_per_run - $calls)
            : 25;
        $orphan_done = 0;
        // Suspend per-add cache invalidation during the orphan pass — without this, each of
        // the ~25 orphans wired per run would force a 5000-post orphan-list rebuild via
        // BPS_Orphan_Detector::invalidate(), making cron runs minutes long. Bust ONCE at
        // the end of the loop so the next dashboard load reflects the new count.
        $cron_suspend_bust = class_exists('BPS_Orphan_Autolink') && BPS_Orphan_Autolink::enabled();
        if ($cron_suspend_bust) BPS_Orphan_Autolink::suspend_cache_bust(true);

        $autolink_on_for_cron = class_exists('BPS_Orphan_Autolink') && BPS_Orphan_Autolink::enabled();

        foreach ($orphans as $o) {
            if ($orphan_done >= $orphan_budget) break;
            $cached = get_post_meta((int) $o['id'], '_bps_orphan_suggestions', true);
            if (is_array($cached) && ($cached['mode'] ?? '') === $orphan_mode
                    && !empty($cached['ts']) && (time() - (int) $cached['ts']) < DAY_IN_SECONDS) {
                    if (!$autolink_on_for_cron || !empty($cached['autolink_attempted'])) {
                        continue;
                    }
            }
            // Larger heuristic pool when autolink is on so ensure_targets can fall back
            // to less-popular candidates when top picks hit the per-source cap.
            $sugs = ($orphan_mode === 'ai' && class_exists('BPS_AI_Helpers'))
                ? BPS_AI_Helpers::internal_link_suggestions((int) $o['id'])
                : BPS_Orphan_Detector::similar_pages((int) $o['id'], $autolink_on_for_cron ? 50 : 5);
            $sugs = array_values(is_array($sugs) ? $sugs : []);
            update_post_meta((int) $o['id'], '_bps_orphan_suggestions', [
                'ts'          => time(),
                'mode'        => $orphan_mode,
                    'suggestions' => $sugs,
                    'autolink_attempted' => $autolink_on_for_cron,
            ]);
            // Cron previously cached suggestions and stopped — when bps_orphan_autolink_enabled
            // is on, the inline path (BPS_Optimizer::process_orphan_item) is the only path that
            // wrote `_bps_autolink_targets`. AI-mode orphans never go through the inline path,
            // so the auto-fix silently failed for the entire AI flow. Run the same wiring here.
            if (class_exists('BPS_Orphan_Autolink') && !empty($sugs)) {
                BPS_Orphan_Autolink::ensure_targets((int) $o['id'], $sugs);
            }
            $orphan_done++;
            if ($orphan_mode === 'ai') $calls++;
            $processed++;
            if ($orphan_mode === 'ai' && $calls < $max_per_run) sleep($delay);
        }
        if ($cron_suspend_bust) {
            BPS_Orphan_Autolink::suspend_cache_bust(false);
            BPS_Orphan_Detector::invalidate();
        }
    }

    $score_after = class_exists('BPS_Score') ? BPS_Score::compute() : 0;
    update_option('bps_last_run', [
        'context' => $context,
        'time' => current_time('mysql'),
        'processed' => $processed,
        'calls' => $calls,
        'score_before' => $score_before,
        'score_after' => $score_after,
    ]);

    if (class_exists('BPS_Audit_Logger')) {
        BPS_Audit_Logger::prune();
        BPS_Audit_Logger::ai_call_prune();
    }
    // Prune old 404 log rows so the table doesn't grow unbounded on public sites with
    // sustained bot traffic. Default: rows with last_hit > 90 days old (filter
    // bps_404_prune_days). Score component only counts last-30-day rows, so anything
    // older is storage bloat.
    if (class_exists('BPS_Redirects')) BPS_Redirects::prune_old_404s();

    // Same TOCTOU guard as the shutdown handler: only delete the lock if it's still ours.
    if ((int) get_option('bps_cron_lock', 0) === $lock_time) {
        delete_option('bps_cron_lock');
    }
    return compact('processed', 'calls', 'score_before', 'score_after');
}
