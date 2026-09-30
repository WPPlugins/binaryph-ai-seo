<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

add_action('binaryph_ai_seo_cron_hook', 'bps_cron_handler');
function bps_cron_handler() {
    if (get_option('bps_schedule_enabled', '0') !== '1') return;
    bps_run_automation('cron');
}

// One-shot worker. Fired ~60s after the user picks AI features on the dashboard, ~10min
// after activation (install-and-forget warmup), and ~1s after Settings → "Run now".
// Same handler as the recurring event; the transient lock serialises overlapping runs.
// Earlier versions bailed without AI features, which left heuristic-only installs idle
// until the first 03:00 cron — a whole day of "install and forget" doing nothing.
add_action('bps_optimize_first_run', 'bps_cron_first_run_handler');
function bps_cron_first_run_handler() {
    if (!class_exists('BPS_Optimizer')) return;
    bps_run_automation('first_run');
}

/**
 * Manual run wrapper (called from Settings → Schedule "Run Now" form).
 * Caller is responsible for nonce + capability checks.
 */
function bps_run_automation_manual() {
    bps_run_automation('manual');
}

// Catch-up chain: when a run finishes with work left over (and made progress), it
// self-schedules this one-shot ~20 minutes out, bounded by the daily AI-call cap.
// The recurring daily run alone is a fixed drip that steady new-content inflow can
// outpace forever — this is what lets the backlog actually converge to zero.
add_action('bps_optimize_catchup', 'bps_catchup_handler');
function bps_catchup_handler() {
    if (get_option('bps_schedule_enabled', '0') !== '1') return;
    if (get_option('bps_catchup_enabled', '1') !== '1') return;
    bps_run_automation('catchup');
}

// Log-table maintenance, independent of the automation toggle: 404 logging and audit
// writes continue while automation is off, and pre-2.9.0 the pruners only ran from the
// automation run's tail — turning the schedule off let three tables grow unbounded.
add_action('bps_maintenance_hook', 'bps_maintenance_handler');
function bps_maintenance_handler() {
    if (class_exists('BPS_Audit_Logger')) {
        BPS_Audit_Logger::prune();
        BPS_Audit_Logger::ai_call_prune();
    }
    if (class_exists('BPS_Redirects')) {
        BPS_Redirects::prune_old_404s();
    }
}

// A post the automation flagged as unfillable (empty/stopword title → nothing to
// generate from) gets another chance as soon as the user edits it.
add_action('save_post', function ($post_id) {
    if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) return;
    delete_post_meta($post_id, '_bps_needs_manual');
    delete_post_meta($post_id, '_bps_fill_attempts');
});

/**
 * LIMIT-1 probe: is there still automation-eligible work? Uses the same candidate
 * query as the run itself (so needs-manual exclusions and dry-run staged values are
 * respected — a backlog of only flagged/staged posts must NOT re-arm the chain), plus
 * a missing-alt probe when the media sweep is enabled. Orphans are deliberately not
 * probed: the orphan pass rides along on every run anyway, and chaining runs just to
 * warm suggestion caches would burn AI budget without moving any dashboard count.
 */
function bps_automation_backlog_remaining($features) {
    // Probe ONLY the enabled fields: a post missing a DISABLED field is not work this
    // automation can do, and counting it would hold the catch-up chain open forever.
    $enabled_fields = [];
    foreach (['focus_kw', 'meta_desc', 'seo_title', 'image_alt'] as $f) {
        if (($features[$f] ?? 'off') !== 'off') $enabled_fields[] = $f;
    }
    if ($enabled_fields) {
        $post_types = ['post', 'page'];
        if (class_exists('WooCommerce')) $post_types[] = 'product';
        foreach ($post_types as $pt) {
            if (!empty(binaryph_ai_seo_get_posts_without_keywords($pt, false, $enabled_fields, 1))) return true;
        }
    }
    if (($features['image_alt'] ?? 'off') !== 'off' && class_exists('BPS_Media_Alt') && BPS_Media_Alt::has_missing()) {
        return true;
    }
    return false;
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
    // stale timestamp can't blindly overwrite a successor's fresh lock. Locks from a hard crash
    // (which skipped the shutdown handler) are forcibly reclaimed after 15 min — comfortably
    // longer than a real AI run (up to ~200 calls × 5s pacing), so an in-progress run can't
    // have its lock stolen mid-flight, which used to cause overlapping runs and duplicate spend.
    $lock_max_age = 15 * MINUTE_IN_SECONDS;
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
    @set_time_limit(120); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort on hosts that disable it; the wall-clock guard below is the real protection.

    // Wall-clock budget: set_time_limit is ignored under FPM kill timers, and a run
    // killed mid-flight used to leave `bps_last_run` stale forever (audit rows said
    // 21:31, the dashboard said four days ago). Stop gracefully with time to spare so
    // the stats write below always happens.
    $run_started = time();
    $run_deadline = $run_started + max(30, (int) apply_filters('bps_cron_time_budget', 100));

    $score_before = class_exists('BPS_Score') ? BPS_Score::compute() : 0;
    $processed = 0;
    $calls = 0;
    // Counts AI calls that came back empty and were rescued by the heuristic fallback.
    // Surfaced on the dashboard so an unattended site with a broken provider is visible
    // ("12 AI calls fell back") instead of failing silently overnight.
    $fallbacks = 0;

    // Let the load balancer pick the provider per call (strategy + failover + cooldowns).
    $platform = null;
    // Pause between AI calls (provider rate-limit courtesy). The router already rotates
    // providers and cools down rate-limited ones, so the default is short; both the
    // option (Settings → AI & Search → Advanced) and the filter can tune it.
    $delay = max(0, (int) apply_filters('bps_ai_call_delay', (int) get_option('bps_ai_call_delay', 2)));
    $max_per_run = max(1, (int) get_option('bps_max_api_calls_per_run', 10));

    // Mark the run as in-progress immediately and keep the record fresh as work lands.
    // If the process dies anyway, the shutdown handler below finalizes it as 'partial'
    // instead of leaving the previous run's numbers on the dashboard.
    $write_last_run = function ($status) use ($context, &$processed, &$calls, &$fallbacks, $score_before, $lock_time) {
        update_option('bps_last_run', [
            'context'      => $context,
            'status'       => $status, // running|partial|complete
            'started'      => $lock_time, // ownership token — see the shutdown finalizer
            'time'         => current_time('mysql'),
            'processed'    => $processed,
            'calls'        => $calls,
            'fallbacks'    => $fallbacks,
            'score_before' => $score_before,
            'score_after'  => 0,
        ]);
    };
    $write_last_run('running');
    // Only finalize OUR record: after this run completes, the same PHP process may keep
    // executing other cron events while a second worker starts a fresh run — without the
    // ownership check this finalizer would stamp that live run 'partial'. Same guard the
    // lock-release finalizer uses.
    register_shutdown_function(function () use ($lock_time) {
        $last = get_option('bps_last_run', []);
        if (is_array($last) && ($last['status'] ?? '') === 'running' && (int) ($last['started'] ?? 0) === $lock_time) {
            $last['status'] = 'partial';
            update_option('bps_last_run', $last);
        }
    });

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

    // AI modes need a provider the ROUTER can actually route to. pool() is the accurate
    // test — bps_has_any_provider_configured() also counts keyed-but-LB-disabled
    // providers, exactly the state that produces an empty chain on every call. Downgrade
    // to heuristic for this run (one clear notice) instead of burning the whole run on
    // guaranteed-empty calls.
    $features_downgraded = false;
    if (in_array('ai', $features, true)) {
        // A missing router class (partial deploy) genuinely means no routable pool —
        // there is no meaningful fallback test, so treat it as empty and downgrade.
        $pool_ok = class_exists('BPS_AI_Router') && !empty(BPS_AI_Router::pool());
        if (!$pool_ok) {
            foreach ($features as $f_key => $f_mode) {
                if ($f_mode === 'ai') $features[$f_key] = 'heuristic';
            }
            // Remembered by the catch-up re-arm at the end of the run: a downgraded run
            // must NOT chain — chaining would heuristic-convert the user's whole AI
            // backlog at 20-minute cadence instead of the bounded one-run-per-schedule
            // the downgrade is meant to be (and the daily AI-call cap can't brake it,
            // since a downgraded run dispatches zero AI calls).
            $features_downgraded = true;
            bps_remember_admin_notice(__('Automation ran heuristic-only: no AI provider is enabled and configured. Check Settings → AI & Search.', 'binaryph-ai-seo'), 'warning');
        }
    }

    $kw_mode    = $features['focus_kw']  ?? 'off';
    $desc_mode  = $features['meta_desc'] ?? 'off';
    $title_mode = $features['seo_title'] ?? 'off';
    $alt_mode   = $features['image_alt'] ?? 'off';
    $orphan_ai  = ($features['orphans']  ?? 'off') === 'ai';

    $any_heuristic = ($kw_mode === 'heuristic' || $desc_mode === 'heuristic' || $title_mode === 'heuristic' || $alt_mode === 'heuristic');

    // Soft wall-clock reservation: when the media sweep or orphan pass has work to do,
    // the post loop may only spend ~65% of the run budget. The call-count reservations
    // below protect the AI budget, but a chain of slow provider timeouts used to spend
    // the whole TIME budget inside the post loop, so the later passes never ran.
    $later_passes = ($alt_mode !== 'off') || (($features['orphans'] ?? 'off') !== 'off');
    $post_loop_deadline = $later_passes
        ? $run_started + (int) floor(($run_deadline - $run_started) * 0.65)
        : $run_deadline;

    // Budget allocator: guarantee each enabled AI feature group a minimum slice of the
    // per-run AI budget instead of leftovers-only. Before this, the post loop routinely
    // consumed the whole cap, the media-library alt sweep got budget=0 and was skipped
    // entirely, and the orphan pass starved the same way — which is exactly why
    // "missing image alt" and "orphan pages" counts never converged on AI-mode sites.
    // Reservations: orphans ~25% (min 2, max half), media alts ~20% (min 2, max quarter);
    // whatever the post loop doesn't use flows to the later passes on top of their slice.
    $reserved_orphan = 0;
    if ($orphan_ai) {
        $reserved_orphan = max(2, (int) ceil($max_per_run * 0.25));
        $reserved_orphan = min($reserved_orphan, max(1, (int) floor($max_per_run / 2)));
    }
    $reserved_media = 0;
    if ($alt_mode === 'ai') {
        $reserved_media = max(2, (int) ceil($max_per_run * 0.20));
        $reserved_media = min($reserved_media, max(1, (int) floor($max_per_run / 4)));
    }
    $post_ai_cap = max(1, $max_per_run - $reserved_orphan - $reserved_media);

    // One AI budget slot per attempt that either dispatched HTTP or failed as a whole
    // chain. Zero-dispatch failures must still brake at the cap — without this, an
    // outage run (every provider skipped pre-dispatch) would iterate the entire
    // candidate list heuristic-converting hundreds of AI-mode fields in one pass
    // instead of the intended ~cap posts. Cache hits and deadline skips stay free.
    $ai_call_counts = function () {
        if (!function_exists('bps_ai_last_call_status')) return true;
        if (bps_ai_last_call_dispatched()) return true;
        return in_array(bps_ai_last_call_status(), ['error', 'budget'], true);
    };
    // Hoisted monthly-budget check: the cap can't un-exhaust mid-run, and per-call
    // gating meant an exhausted month re-ran the budget SUM query (and re-queued the
    // notice) for every field of every candidate post. Exhausted = AI fields DEFER
    // (tomorrow's run tries AI first after the monthly reset) rather than mass
    // heuristic-fill, matching the per-run cap's documented contract.
    $monthly_budget_ok = !function_exists('bps_within_budget') || bps_within_budget();

    if ($kw_mode !== 'off' || $desc_mode !== 'off' || $title_mode !== 'off' || $alt_mode !== 'off') {

        $post_types = ['post', 'page'];
        if (class_exists('WooCommerce')) $post_types[] = 'product';

        // Candidate query covers ONLY the enabled fields (same list as
        // bps_automation_backlog_remaining()). Passing `true` (missing ANY of the four)
        // let posts missing only a DISABLED field fill the LIMIT window as no-ops,
        // starving posts this run could actually fix.
        $enabled_fields = [];
        foreach (['focus_kw', 'meta_desc', 'seo_title', 'image_alt'] as $f) {
            if (($features[$f] ?? 'off') !== 'off') $enabled_fields[] = $f;
        }

        foreach ($post_types as $post_type) {
            // Stop when AI cap is exhausted AND nothing else is heuristic-mode.
            if ($calls >= $post_ai_cap && !$any_heuristic) break;
            if ($items_done >= $heuristic_cap) break;

            // Catch-up runs drain the tail oldest-first; the regular scheduled run keeps
            // serving fresh content newest-first. The two orderings meet in the middle,
            // so old backlog can no longer be starved forever by steady new publishing.
            $posts = binaryph_ai_seo_get_posts_without_keywords($post_type, false, $enabled_fields, 2000, $context === 'catchup' ? 'ASC' : 'DESC');
            foreach ($posts as $post) {
                if ($items_done >= $heuristic_cap) break 2;
                if ($calls >= $post_ai_cap && !$any_heuristic) break 2;
                // Leave headroom for the media sweep + orphan pass + final stats write.
                if (time() > $post_loop_deadline) break 2;

                // get_the_title() is display-escaped (wptexturize → &#8217; etc.); decode so
                // entities don't leak into heuristics, AI prompts and stored keywords/titles.
                $title = html_entity_decode((string) get_the_title($post->ID), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $keyword = binaryph_ai_seo_get_existing_keyword($post->ID);
                $desc = binaryph_ai_seo_get_existing_description($post->ID);
                $thumb_id = get_post_thumbnail_id($post->ID);
                $alt = $thumb_id ? get_post_meta($thumb_id, '_wp_attachment_image_alt', true) : 'N/A';
                // Dry-run: a value already staged in shadow meta counts as existing, so the
                // cron doesn't regenerate (and re-bill) the same post on every run while the
                // user reviews staged changes.
                if (get_option('bps_dry_run_mode', '0') === '1') {
                    if ($keyword === '') $keyword = (string) get_post_meta($post->ID, '_bps_proposed_focus_kw', true);
                    if ($desc === '')    $desc    = (string) get_post_meta($post->ID, '_bps_proposed_meta_desc', true);
                    if ($thumb_id && empty($alt)) $alt = (string) get_post_meta($thumb_id, '_bps_proposed_image_alt', true);
                }
                $touched = false;
                $did_ai_call = false;
                // True when a generation branch actually ran (AI and/or heuristic) and
                // still produced nothing — the signature of an unfillable post (empty or
                // stopword-only title). Distinct from "deferred because the AI budget ran
                // out", which must NOT count as a failure. An AI branch only qualifies
                // when the chain was CONCLUSIVE (a provider answered): a provider outage
                // says nothing about the post, and pre-2.8.2 three broken-provider runs
                // permanently flagged perfectly fillable posts as needs-manual.
                $gen_failed = false;
                $ai_opts = ['deadline' => $post_loop_deadline];

                // Every AI branch below falls back to the heuristic when the provider chain
                // yields nothing (network down, bad key, empty response, monthly budget hit).
                // Without the fallback an unattended site with a broken provider makes zero
                // progress forever — install-and-forget requires the run to always fill
                // SOMETHING. Budget-capped-this-run ($calls >= cap) is different: the field
                // is deferred so tomorrow's run can still try AI first.
                // Distinguishes "keyword missing because generation can't produce one"
                // (heuristic-fill the dependents now) from "keyword missing because this
                // run's AI budget is spent" (defer the dependents so tomorrow's run can
                // still try AI first — the design contract in the comment above).
                $kw_budget_deferred = false;

                // Set when the kw AI attempt was INCONCLUSIVE (provider outage) and no
                // keyword resulted: dependent desc/title must then defer like a budget
                // skip — tomorrow's healthy run may derive the AI keyword and generate
                // AI dependents, which a heuristic fill today would permanently forfeit.
                $kw_inconclusive = false;

                if (empty($keyword) && $kw_mode !== 'off') {
                    $kw_attempted = false;
                    $kw_conclusive = true;
                    if ($kw_mode === 'ai' && $monthly_budget_ok && $calls < $post_ai_cap) {
                        $keyword = binaryph_ai_seo_get_focus_keywords($title, $platform, $ai_opts);
                        $kw_status = bps_ai_last_call_status();
                        if (bps_ai_last_call_dispatched()) $did_ai_call = true;
                        if ($ai_call_counts()) $calls++;
                        if ($kw_status === 'budget' || $kw_status === 'deadline') {
                            // Monthly cap tripped mid-run, or the wall-clock budget lapsed —
                            // neither says anything about the post. Defer like a per-run cap
                            // skip so tomorrow's run tries AI first instead of permanently
                            // locking in a heuristic value.
                            if ($kw_status === 'budget') $monthly_budget_ok = false;
                            $kw_budget_deferred = true;
                        } else {
                            $kw_attempted = true;
                            $kw_conclusive = in_array($kw_status, ['ok', 'empty', 'cache'], true);
                            $kw_inconclusive = !$kw_conclusive;
                            if ($keyword === '') {
                                $keyword = BPS_Optimizer::heuristic_focus_kw($title);
                                $fallbacks++;
                            }
                        }
                    } elseif ($kw_mode === 'heuristic') {
                        $keyword = BPS_Optimizer::heuristic_focus_kw($title);
                        $kw_attempted = true;
                    } elseif ($kw_mode === 'ai') {
                        $kw_budget_deferred = true;
                    }
                    if ($keyword !== '') {
                        bps_set_field($post->ID, 'focus_kw', $keyword, $context);
                        $touched = true;
                    } elseif ($kw_attempted && $kw_conclusive) {
                        $gen_failed = true;
                    }
                }

                if (empty($desc) && $desc_mode !== 'off') {
                    $desc_attempted = false;
                    $desc_conclusive = true;
                    if ($desc_mode === 'ai' && !empty($keyword) && $monthly_budget_ok && $calls < $post_ai_cap) {
                        if ($did_ai_call) sleep($delay);
                        $desc = binaryph_ai_seo_get_meta_description($title, $keyword, $platform, $ai_opts);
                        $desc_status = bps_ai_last_call_status();
                        if (bps_ai_last_call_dispatched()) $did_ai_call = true;
                        if ($ai_call_counts()) $calls++;
                        if ($desc_status === 'budget' || $desc_status === 'deadline') {
                            // Defer — leaves the field empty so a later run can still
                            // generate it with AI, matching the per-run cap contract.
                            if ($desc_status === 'budget') $monthly_budget_ok = false;
                        } else {
                            $desc_attempted = true;
                            $desc_conclusive = in_array($desc_status, ['ok', 'empty', 'cache'], true);
                            if ($desc === '') {
                                $desc = BPS_Optimizer::heuristic_meta_desc($post->ID);
                                $fallbacks++;
                            }
                        }
                    } elseif ($desc_mode === 'heuristic' || ($desc_mode === 'ai' && empty($keyword) && !$kw_budget_deferred && !$kw_inconclusive)) {
                        // AI-mode snippets need a keyword for the prompt; when no keyword could
                        // be derived at all the AI path can never run, so heuristic-fill now
                        // instead of starving this post on every future run. Budget-deferred
                        // keywords are NOT that case — those posts wait for tomorrow's AI.
                        $desc = BPS_Optimizer::heuristic_meta_desc($post->ID);
                        $desc_attempted = true;
                    }
                    if ($desc !== '') {
                        bps_set_field($post->ID, 'meta_desc', $desc, $context);
                        $touched = true;
                    } elseif ($desc_attempted && $desc_conclusive) {
                        // Snippets/titles previously had no strike accounting at all, so a
                        // post whose snippet can never be generated re-burned AI budget on
                        // every single run forever.
                        $gen_failed = true;
                    }
                }

                // SEO title: explicit fill (so the score gives credit + the front-end uses our value
                // instead of falling back to WP's default). Heuristic appends the brand and clamps
                // to 60 chars; AI rewrites for click-through.
                $existing_title = bps_get_field($post->ID, 'seo_title');
                if ($existing_title === '' && get_option('bps_dry_run_mode', '0') === '1') {
                    $existing_title = (string) get_post_meta($post->ID, '_bps_proposed_seo_title', true);
                }
                if ($existing_title === '' && $title_mode !== 'off') {
                    $st = '';
                    $st_attempted = false;
                    $st_conclusive = true;
                    if ($title_mode === 'ai' && !empty($keyword) && $monthly_budget_ok && $calls < $post_ai_cap) {
                        if ($did_ai_call) sleep($delay);
                        $st = bps_get_seo_title($title, $keyword, $platform, $ai_opts);
                        $st_status = bps_ai_last_call_status();
                        if (bps_ai_last_call_dispatched()) $did_ai_call = true;
                        if ($ai_call_counts()) $calls++;
                        if ($st_status === 'budget' || $st_status === 'deadline') {
                            if ($st_status === 'budget') $monthly_budget_ok = false;
                        } else {
                            $st_attempted = true;
                            $st_conclusive = in_array($st_status, ['ok', 'empty', 'cache'], true);
                            if ($st === '') {
                                $st = BPS_Optimizer::heuristic_seo_title($post->ID, $title);
                                $fallbacks++;
                            }
                        }
                    } elseif ($title_mode === 'heuristic' || ($title_mode === 'ai' && empty($keyword) && !$kw_budget_deferred && !$kw_inconclusive)) {
                        $st = BPS_Optimizer::heuristic_seo_title($post->ID, $title);
                        $st_attempted = true;
                    }
                    if ($st !== '') {
                        bps_set_field($post->ID, 'seo_title', $st, $context);
                        $touched = true;
                    } elseif ($st_attempted && $st_conclusive) {
                        $gen_failed = true;
                    }
                }

                // Image alt: describe the featured image when it lacks alt text. AI mode uses the
                // vision-capable provider path; heuristic (and any AI failure) falls back to the
                // keyword or post title. Honor dry-run by writing to shadow meta.
                if ($alt_mode !== 'off' && $thumb_id && empty($alt)) {
                    $alt_value = '';
                    $alt_attempted = false;
                    $alt_conclusive = true;
                    if ($alt_mode === 'ai' && $monthly_budget_ok && $calls < $post_ai_cap) {
                        if ($did_ai_call) sleep($delay);
                        $alt_url = class_exists('BPS_Media_Alt')
                            ? BPS_Media_Alt::vision_url($thumb_id)
                            : (string) wp_get_attachment_url($thumb_id);
                        $alt_value = bps_get_image_alt($title, $alt_url, $platform, $ai_opts);
                        $alt_status = bps_ai_last_call_status();
                        $alt_dispatched = bps_ai_last_call_dispatched();
                        if ($alt_dispatched) $did_ai_call = true;
                        if ($ai_call_counts()) $calls++;
                        if ($alt_status === 'budget') {
                            $monthly_budget_ok = false;
                        } elseif ($alt_value === '' && !$alt_dispatched && !bps_ai_last_call_image_failed()) {
                            // Whole chain skipped without a single request for a RUN-LEVEL
                            // reason (no vision-capable model configured, or the deadline
                            // lapsed) — defer to a later run instead of permanently writing
                            // the keyword/title fallback for an alt the user asked to be
                            // AI-generated. A failed IMAGE download is different: the image
                            // itself is the blocker, so the heuristic fallback below is the
                            // right permanent answer (else the count never converges).
                        } else {
                            $alt_attempted = true;
                            $alt_conclusive = in_array($alt_status, ['ok', 'empty', 'cache'], true);
                        }
                    } elseif ($alt_mode === 'heuristic') {
                        $alt_attempted = true;
                    }
                    // A budget-skipped AI alt is deferred to the next run — writing the
                    // keyword/title now would permanently lock in a heuristic value the
                    // user asked to be AI-generated.
                    if ($alt_value === '' && $alt_attempted) $alt_value = $keyword ?: $title;
                    if ($alt_value !== '') {
                        $alt_clean = sanitize_text_field($alt_value);
                        if (get_option('bps_dry_run_mode', '0') === '1') {
                            update_post_meta($thumb_id, '_bps_proposed_image_alt', $alt_clean);
                        } else {
                            update_post_meta($thumb_id, '_wp_attachment_image_alt', $alt_clean);
                            BPS_Audit_Logger::log($thumb_id, 'image_alt', '', $alt_clean, $context);
                        }
                        $touched = true;
                    } elseif ($alt_attempted && $alt_conclusive) {
                        $gen_failed = true;
                    }
                }

                if ($touched) {
                    $processed++;
                    $items_done++;
                    delete_post_meta($post->ID, '_bps_fill_attempts');
                } elseif ($gen_failed) {
                    // Nothing could be generated for this post (empty/stopword title, or
                    // the model conclusively produced nothing). After 3 strikes, flag it
                    // for manual attention and stop selecting it — otherwise it re-burns
                    // AI calls every run forever while the dashboard count silently never
                    // drops. Editing the post clears the flag; the stored timestamp also
                    // expires it after 30 days (see the candidate query) so a flag can
                    // never permanently orphan a post the way the old boolean did.
                    $attempts = (int) get_post_meta($post->ID, '_bps_fill_attempts', true) + 1;
                    if ($attempts >= 3) {
                        update_post_meta($post->ID, '_bps_needs_manual', time());
                        delete_post_meta($post->ID, '_bps_fill_attempts');
                    } else {
                        update_post_meta($post->ID, '_bps_fill_attempts', $attempts);
                    }
                }

                if ($did_ai_call && $calls < $max_per_run) sleep($delay);
            }
        }
        // Post loop done (or budget/deadline hit) — snapshot progress so a later fatal
        // still leaves truthful numbers.
        $write_last_run('running');
    }

    // ---- Media library alt sweep ----
    // The dashboard "missing image alt" card counts EVERY image attachment, but the post
    // loop above only reaches featured images. Sweep the rest of the library here so the
    // count converges to zero over daily runs with no user action. The budget allocator
    // above reserved a slice for this pass, so the post loop can no longer starve it to
    // zero; whatever the post loop left unused flows in on top of the reservation.
    if ($alt_mode !== 'off' && class_exists('BPS_Media_Alt') && $items_done < $heuristic_cap && time() <= $run_deadline) {
        $media_ai_budget = 0;
        // $monthly_budget_ok gate: an exhausted month must DEFER AI-mode sweep items
        // (media_limit becomes 0 below, skipping the sweep) — running it would burn the
        // batch converting AI-requested alts to heuristics and re-fire the budget notice
        // per image, exactly what the hoisted check exists to prevent.
        if ($alt_mode === 'ai' && $monthly_budget_ok) {
            $media_ai_budget = max(0, ($max_per_run - $reserved_orphan) - $calls);
            // Tiny caps (cap<=2 with orphans also AI): the max(1,...) clamp on
            // $post_ai_cap can hand the media slice to the post loop, zeroing this
            // budget on EVERY run. Alternate days between the sweep and the orphan
            // pass so neither starves permanently.
            if ($media_ai_budget < 1 && $reserved_media > 0 && ((int) floor(time() / DAY_IN_SECONDS)) % 2 === 0) {
                $media_ai_budget = min($reserved_media, max(0, $max_per_run - $calls));
            }
        }
        $media_limit = ($alt_mode === 'ai')
            ? min($media_ai_budget, 25)
            : min(100, $heuristic_cap - $items_done);
        if ($media_limit > 0) {
            $r = BPS_Media_Alt::process_batch($media_limit, $alt_mode, $media_ai_budget, $context, $delay, $run_deadline);
            $processed  += $r['filled'];
            $items_done += $r['filled'];
            $calls      += $r['calls'];
            $write_last_run('running');
        }
    }

    // Field-work progress snapshot for the catch-up re-arm: the orphan pass below
    // increments $processed for pure suggestion-cache warming, which must not count as
    // chain progress — the backlog probe doesn't measure orphans, and counting them
    // would let stale-orphan churn re-arm the chain forever (72 runs/day) while the
    // probed field backlog never moves.
    $field_processed = $processed;

    // ---- Orphans ----
    // Cache up to N orphan suggestion sets per run. The orphans tab reads `_bps_orphan_suggestions`
    // post meta on render, so a few daily runs warm the whole site over a week.
    $orphan_mode = $features['orphans'] ?? 'off';
    if ($orphan_mode !== 'off' && class_exists('BPS_Orphan_Detector') && time() <= $run_deadline) {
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
            if (time() > $run_deadline) break;
            $cached = get_post_meta((int) $o['id'], '_bps_orphan_suggestions', true);
            if (BPS_Orphan_Detector::suggestions_fresh($cached, $orphan_mode)) {
                    if (!$autolink_on_for_cron || !empty($cached['autolink_attempted'])) {
                        continue;
                    }
            }
            // Larger heuristic pool when autolink is on so ensure_targets can fall back
            // to less-popular candidates when top picks hit the per-source cap.
            if (function_exists('bps_ai_state_reset')) bps_ai_state_reset();
            $sugs = ($orphan_mode === 'ai' && class_exists('BPS_AI_Helpers'))
                ? BPS_AI_Helpers::internal_link_suggestions((int) $o['id'], 30, ['deadline' => $run_deadline])
                : BPS_Orphan_Detector::similar_pages((int) $o['id'], $autolink_on_for_cron ? 50 : 5);
            $did_orphan_ai = ($orphan_mode === 'ai') && function_exists('bps_ai_last_call_dispatched') && bps_ai_last_call_dispatched();
            $sugs = array_values(is_array($sugs) ? $sugs : []);
            if (empty($sugs) && $orphan_mode === 'ai') {
                // AI yielded nothing (provider failure or unusable JSON). Without a fallback
                // the empty list would be cached and — with autolink on — the orphan
                // would stay unwired. Heuristic similar-pages keeps the run productive; the
                // cache keeps mode 'ai' so the next refresh retries the provider.
                $sugs = array_values((array) BPS_Orphan_Detector::similar_pages((int) $o['id'], $autolink_on_for_cron ? 50 : 5));
                $fallbacks++;
            }
            // Cron previously cached suggestions and stopped — when bps_orphan_autolink_enabled
            // is on, the inline path (BPS_Optimizer::process_orphan_item) is the only path that
            // wrote `_bps_autolink_targets`. AI-mode orphans never go through the inline path,
            // so the auto-fix silently failed for the entire AI flow. Run the same wiring here,
            // BEFORE caching, so the wired count lands in the cache and an unproductive attempt
            // (nothing wired) retries on the short TTL instead of parking for a week.
            $wired = 0;
            if (class_exists('BPS_Orphan_Autolink') && !empty($sugs)) {
                $wired = (int) BPS_Orphan_Autolink::ensure_targets((int) $o['id'], $sugs);
            }
            BPS_Orphan_Detector::cache_suggestions((int) $o['id'], $orphan_mode, $sugs, $autolink_on_for_cron, $wired);
            $orphan_done++;
            // Only count AI budget for calls that actually left the server — cache hits
            // and candidate-less early returns used to eat the orphan budget as no-ops.
            if ($did_orphan_ai) $calls++;
            $processed++;
            if ($did_orphan_ai && $calls < $max_per_run) sleep($delay);
        }
        if ($cron_suspend_bust) {
            BPS_Orphan_Autolink::suspend_cache_bust(false);
            BPS_Orphan_Detector::invalidate();
        }
    }

    $score_after = class_exists('BPS_Score') ? BPS_Score::compute() : 0;
    update_option('bps_last_run', [
        'context'      => $context,
        // 'truncated' = the wall-clock guard stopped the run early (still a clean finish;
        // remaining work simply waits for the next run). The shutdown handler upgrades a
        // still-'running' record to 'partial' when the process dies uncleanly.
        'status'       => (time() > $run_deadline) ? 'truncated' : 'complete',
        'started'      => $lock_time,
        'time'         => current_time('mysql'),
        'processed'    => $processed,
        'calls'        => $calls,
        'fallbacks'    => $fallbacks,
        'score_before' => $score_before,
        'score_after'  => $score_after,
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

    // ---- Catch-up chain ----
    // Daily AI-call accounting (site-timezone day, same convention as the monthly gate).
    $today = wp_date('Y-m-d');
    $daily = get_option('bps_auto_calls_today', []);
    if (!is_array($daily) || ($daily['date'] ?? '') !== $today) {
        $daily = ['date' => $today, 'calls' => 0];
    }
    $daily['calls'] += $calls;
    if (false === add_option('bps_auto_calls_today', $daily, '', 'no')) {
        update_option('bps_auto_calls_today', $daily, false);
    }

    // Re-arm a follow-up run iff: both toggles on, this run was NOT provider-downgraded,
    // work remains, and THIS run made FIELD progress (a zero-progress run — provider
    // outage, everything deferred — breaks the chain so it can't spin all night; the
    // next regular scheduled run re-arms it. Orphan cache warming deliberately doesn't
    // count — see $field_processed above). The 20-minute spacing clears the 15-minute
    // stale-lock window, so a catch-up event can never race a live run into double spend.
    if (get_option('bps_schedule_enabled', '0') === '1'
            && get_option('bps_catchup_enabled', '1') === '1'
            && !$features_downgraded
            && ($field_processed > 0 || $calls > 0)
            && !wp_next_scheduled('bps_optimize_catchup')
            && bps_automation_backlog_remaining($features)) {
        $ai_on = in_array('ai', $features, true);
        $daily_cap = max(1, (int) apply_filters('bps_daily_ai_call_cap', (int) get_option('bps_daily_ai_call_cap', 50)));
        if (!$ai_on || ($monthly_budget_ok && $daily['calls'] < $daily_cap)) {
            $delay_s = max(5 * MINUTE_IN_SECONDS, (int) apply_filters('bps_catchup_delay', 20 * MINUTE_IN_SECONDS));
            wp_schedule_single_event(time() + $delay_s, 'bps_optimize_catchup');
        } elseif ($ai_on && $monthly_budget_ok) {
            // Daily cap reached with work left: resume shortly after the counter's
            // site-local midnight reset. Without this, a weekly schedule would stall
            // the chain for days instead of hours once the cap tripped.
            $next_midnight = (new DateTimeImmutable('tomorrow', wp_timezone()))->getTimestamp();
            wp_schedule_single_event($next_midnight + 5 * MINUTE_IN_SECONDS, 'bps_optimize_catchup');
        }
    }

    // Same TOCTOU guard as the shutdown handler: only delete the lock if it's still ours.
    if ((int) get_option('bps_cron_lock', 0) === $lock_time) {
        delete_option('bps_cron_lock');
    }
    return compact('processed', 'calls', 'score_before', 'score_after');
}
