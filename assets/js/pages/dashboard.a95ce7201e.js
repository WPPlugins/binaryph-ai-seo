(function () {
    'use strict';
    if (!window.BPS) return;

    var btn = /** @type {HTMLInputElement} */ (document.getElementById('bps-optimize-btn'));
    var preview = document.getElementById('bps-optimize-preview');
    var i18n = (window.bpsCore && window.bpsCore.i18n) || {};

    /**
     * @param {string | null} s
     */
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (/** @type {string} */ c) {
            return /** @type {Record<string, string>} */ ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[c];
        });
    }

    /**
     * Substitutes %1, %2, ... with the extra arguments.
     * @type {(tpl: string, ...values: unknown[]) => string}
     */
    function fmt(tpl) {
        var args = arguments;
        return String(tpl).replace(/%(\d+)/g, function (m, n) {
            var v = args[parseInt(n, 10)];
            return v == null ? m : String(v);
        });
    }

    /**
     * @param {{ total: number; done: number; label: any; score: any; }} state
     */
    function buildProgressUI(state) {
        var total = state.total || 0;
        var done = state.done || 0;
        var pct = total ? Math.round((done / total) * 100) : 0;
        return ''
            + '<div class="bps-form-row"><strong>' + (state.label || i18n.optimizing || 'Optimizing...') + '</strong>'
            + '<div class="bps-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + pct + '"><div class="bps-progress-bar" style="width:' + pct + '%"></div></div>'
            + '<div class="bps-card-meta" style="margin-top:6px">' + done + ' / ' + total + ' · ' + pct + '%</div></div>'
            + '<div class="bps-ticker" id="bps-ticker"></div>'
            + '<div style="display:flex;gap:8px;margin-top:12px">'
            + '<button type="button" class="bps-btn" id="bps-pause">' + esc(i18n.pause || 'Pause') + '</button>'
            + '<button type="button" class="bps-btn bps-btn-danger" id="bps-cancel">' + esc(i18n.cancel || 'Cancel') + '</button>'
            + '<span class="bps-spacer" style="flex:1"></span>'
            + '<span class="bps-card-meta" id="bps-score-live">' + esc(i18n.score || 'Score:') + ' ' + (state.score || 0) + '</span>'
            + '</div>';
    }

    /**
     * @param {{ ok: any; changed: any[]; error: string; title: any; post_id: string; }} item
     */
    function appendTicker(item) {
        var ticker = document.getElementById('bps-ticker');
        if (!ticker || !item) return;
        var row = document.createElement('div');
        row.className = 'bps-ticker-row';
        row.dataset.ok = item.ok ? '1' : '0';
        var icon = item.ok ? '✓' : '✗';
        var changes = (item.changed && item.changed.length) ? ': ' + item.changed.join(', ') : (item.error ? ': ' + item.error : '');
        row.textContent = icon + ' "' + (item.title || '#' + item.post_id) + '"' + changes;
        ticker.insertBefore(row, ticker.firstChild);
    }

    /**
     * @param {{ el?: HTMLElement, close: (result?: unknown) => void }} modalRef
     */
    function runOptimizer(modalRef) {
        var stopped = false;
        var paused = false;
        var inFlight = false;
        var fails = 0;
        var retryToasted = false;
        var pauseBtn = /** @type {HTMLElement} */ (document.getElementById('bps-pause'));
        var cancelBtn = document.getElementById('bps-cancel');
        if (pauseBtn) pauseBtn.addEventListener('click', function () {
            if (!paused) {
                // Flip client-side first so the in-flight /step response stops the loop
                // immediately; the server-side pause makes further steps no-ops.
                paused = true;
                pauseBtn.textContent = i18n.resume || 'Resume';
                BPS.rest('/optimize/pause', { method: 'POST' })
                    .then(function () { BPS.toast(i18n.paused || 'Paused', 'info', 2000); })
                    .catch(function () {});
            } else {
                paused = false;
                pauseBtn.textContent = i18n.pause || 'Pause';
                BPS.rest('/optimize/resume', { method: 'POST' })
                    .then(function () { BPS.toast(i18n.resumed || 'Resumed', 'info', 2000); tick(); })
                    .catch(function (e) {
                        paused = true;
                        pauseBtn.textContent = i18n.resume || 'Resume';
                        BPS.toast((e && e.message) || (i18n.could_not_resume || 'Could not resume'), 'error');
                    });
            }
        });
        if (cancelBtn) cancelBtn.addEventListener('click', function () {
            BPS.rest('/optimize/cancel', { method: 'POST' }).then(function () {
                stopped = true;
                BPS.rest('/optimize/cleanup', { method: 'POST' }).catch(function () {});
                if (modalRef) modalRef.close(false);
                BPS.toast(i18n.cancelled || 'Cancelled', 'info');
            });
        });

        // Batch up to 5 items per /step request to slash WP-bootstrap overhead, and poll at
        // 750ms (instead of 200ms) so shared hosts (Hostinger, etc.) don't see saturation.
        var BATCH_SIZE = 5;
        var POLL_INTERVAL_MS = 750;

        function tick() {
            if (stopped || paused || inFlight) return;
            inFlight = true;
            BPS.rest('/optimize/step', { method: 'POST', data: { count: BATCH_SIZE } }).then(function (res) {
                inFlight = false;
                fails = 0;
                retryToasted = false;
                if (stopped) return;
                var items = (res.items && res.items.length) ? res.items : (res.item ? [res.item] : []);
                items.forEach(appendTicker);
                var state = res.state || {};
                var total = state.total || 0, done = state.done || 0;
                var pct = total ? Math.round((done / total) * 100) : 100;
                var bar = /** @type {HTMLElement} */ (document.querySelector('.bps-progress-bar'));
                var pr  = document.querySelector('.bps-progress');
                if (bar) bar.style.width = pct + '%';
                if (pr)  pr.setAttribute('aria-valuenow', String(pct));
                var meta = pr ? /** @type {ParentNode} */ (pr.parentNode).querySelector('.bps-card-meta') : null;
                if (meta) meta.textContent = done + ' / ' + total + ' · ' + pct + '%';
                var live = document.getElementById('bps-score-live');
                if (live) live.textContent = (i18n.score || 'Score:') + ' ' + (state.score || 0);

                // Gate on the client-side paused flag only. A step response that
                // was in flight when the user paused-then-quickly-resumed still
                // reports the stale server paused state - trusting it would
                // strand the loop while the button reads "Pause". If the server
                // really is paused, step() just no-ops until our resume lands.
                if (state.remaining > 0 && !paused) {
                    setTimeout(tick, POLL_INTERVAL_MS);
                } else if (state.cancelled) {
                    BPS.rest('/optimize/cleanup', { method: 'POST' }).catch(function () {});
                    if (modalRef) modalRef.close(false);
                } else if (state.remaining === 0) {
                    var delta = (state.score_after || state.score || 0) - (state.score_before || 0);
                    var msg = fmt(i18n.done_score || 'Done! Your SEO score is now %1 (%2).', (state.score_after || state.score || 0), (delta >= 0 ? '+' : '') + delta);
                    BPS.rest('/optimize/cleanup', { method: 'POST' }).catch(function () {});
                    BPS.toast(msg, 'success', 6000);
                    if (state.capped) {
                        BPS.toast(i18n.run_capped || 'This run hit the per-run cap: click Optimize again to keep going.', 'info', 7000);
                    }
                    BPS.confetti();
                    if (modalRef) modalRef.close(true);
                    setTimeout(function(){ window.location.reload(); }, 1200);
                }
            }).catch(function (e) {
                inFlight = false;
                fails++;
                // Transient hiccup (shared-host timeout, blip): back off and retry
                // instead of stranding the run. Give up after 5 consecutive failures.
                if (fails <= 4 && !stopped && !paused) {
                    if (!retryToasted) {
                        retryToasted = true;
                        BPS.toast(i18n.retrying || 'Connection hiccup: retrying…', 'info', 2500);
                    }
                    setTimeout(tick, 2000 * fails);
                    return;
                }
                BPS.toast(e.message || (i18n.optimization_stopped || 'Optimization stopped'), 'error');
            });
        }
        tick();
    }

    /**
     * @param {Record<string, string> | undefined} features
     * @param {number} itemsLimit
     */
    function startRunWithFeatures(features, itemsLimit) {
        BPS.rest('/optimize/start', { method: 'POST', data: { features: features, items_limit: itemsLimit } }).then(function (state) {
            // /optimize/start persists the map server-side; mirror it into the page snapshot.
            if (window.bpsCore && (!state || state.error !== 'no_provider')) window.bpsCore.opt_features = features;
            if (state && state.error === 'no_provider') {
                BPS.modal({
                    title: 'Add an AI provider first',
                    body: '<p>' + state.message + '</p>',
                    okLabel: 'Open settings',
                    cancelLabel: 'Not now',
                    onOk: function (close) { window.location.href = state.settings_url; close(true); },
                });
                return;
            }

            var inlineCount = (state && state.total) || 0;
            var scheduledFeatures = (state && state.scheduled) || [];

            // Honest ETA for the background AI work, from the server-side forecast.
            function aiScheduleMessage() {
                var f = state && state.forecast;
                var base = 'AI features (' + scheduledFeatures.join(', ') + ') run in the background. First batch starts within a minute';
                if (!f || !f.backlog_calls) return base + '.';
                if (state.catchup_enabled === false) {
                    return base + '. ~' + f.backlog_calls + ' AI calls needed: catch-up mode is off, so this proceeds one scheduled run at a time (enable it in Settings → Automation to finish sooner).';
                }
                if (f.verdict === 'days' && f.days) {
                    return base + '; ~' + f.backlog_calls + ' AI calls needed at up to ' + f.budget_per_day + '/day: done in about ' + f.days + ' day' + (f.days === 1 ? '' : 's') + '. Progress shows under "Last automation run".';
                }
                if (f.verdict === 'never') {
                    return base + ', but at ~' + f.budget_per_day + ' calls/day your site publishes faster than automation can fill: raise the daily limit in Settings → Automation.';
                }
                return base + '.';
            }

            // Case 1: no inline work - only AI was selected. Skip the progress modal.
            if (inlineCount === 0) {
                if (scheduledFeatures.length) {
                    BPS.toast(aiScheduleMessage(), 'success', 9000);
                } else {
                    BPS.toast('Nothing to do: every selected feature is already filled.', 'info', 5000);
                }
                setTimeout(function () { window.location.reload(); }, 2500);
                return;
            }

            // Case 2: heuristic features have a queue - show progress + later toast about AI.
            var bodyEl = document.createElement('div');
            bodyEl.innerHTML = buildProgressUI(state);
            var schedNote = scheduledFeatures.length
                ? '<p class="bps-card-meta" style="margin-top:8px">' + aiScheduleMessage().replace(/</g, '&lt;') + '</p>'
                : '';
            bodyEl.insertAdjacentHTML('beforeend', schedNote);
            var m = BPS.modal({
                title: 'Optimizing your site',
                body: bodyEl,
                okLabel: 'Run in background',
                cancel: false,
                onOk: function (close) { close(false); },
            });
            runOptimizer(m);
        }).catch(BPS.restCatch);
    }

    /** @type {Record<string, { label: string, desc: string }>} */
    var FEATURE_LABELS = {
        focus_kw:  { label: 'Missing keyword',    desc: 'Pulls 1-3 strong words from each post title.' },
        meta_desc: { label: 'Missing snippet',    desc: 'Uses the post excerpt or first 155 chars of content.' },
        seo_title: { label: 'Missing SEO title',  desc: 'Adds the brand suffix and clamps to 60 chars.' },
        image_alt: { label: 'Missing image alt',  desc: 'Fills featured images now; the daily automation sweeps the rest of the media library.' },
        orphans:   { label: 'Orphan pages',       desc: 'With the Orphan auto-link toggle on, each orphan gets a live Related: link. Otherwise caches suggestions for Tools → Orphans.' },
    };
    /** @type {Record<string, string>} */
    var FEATURE_LABELS_AI = {
        focus_kw:  'AI rewrites the title into a tight focus keyword.',
        meta_desc: 'AI writes a snippet of up to 155 characters from the post content.',
        seo_title: 'AI rewrites the title for click-through (kept under 60 chars).',
        image_alt: 'Vision-capable providers describe the image. Heuristic fallback if not.',
        orphans:   'AI suggests the best source posts to add an internal link from.',
    };

    /**
     * @param {string} key
     * @param {{ hasProvider: any; counts: any; features: any; }} opts
     */
    function buildFeatureRow(key, opts) {
        var has = !!opts.hasProvider;
        var current = (opts.features && opts.features[key]) || 'heuristic';
        var count = parseInt(opts.counts[key] || 0, 10);
        // Do NOT force zero-count features to 'off': the picker persists the map to the
        // daily cron config, so a transient "nothing to fix today" used to permanently
        // disable that feature for all FUTURE content. Keep the saved mode selected and
        // just tell the user there's nothing to do right now.
        var aiAttr = has ? '' : ' disabled';
        var zeroHint = count === 0
            ? ' <span class="bps-card-meta">' + esc(i18n.nothing_now || 'Nothing to fix now: mode still applies to new content.') + '</span>'
            : '';
        return ''
            + '<div class="bps-feature-row" data-feature="' + key + '">'
            +   '<div class="bps-feature-meta">'
            +     '<strong>' + FEATURE_LABELS[key].label + '</strong>'
            +     ' <span class="bps-pill" data-state="' + (count > 0 ? 'idle' : 'ready') + '">' + count + '</span>'
            +     '<div class="bps-card-meta">' + FEATURE_LABELS[key].desc + zeroHint + '</div>'
            +   '</div>'
            +   '<div class="bps-feature-modes">'
            +     '<label><input type="radio" name="bps-feat-' + key + '" value="heuristic"' + (current === 'heuristic' ? ' checked' : '') + '> Heuristic</label>'
            +     '<label title="' + FEATURE_LABELS_AI[key] + '"><input type="radio" name="bps-feat-' + key + '" value="ai"' + (current === 'ai' ? ' checked' : '') + aiAttr + '> AI <span class="bps-card-meta">(scheduled)</span></label>'
            +     '<label><input type="radio" name="bps-feat-' + key + '" value="off"' + (current === 'off' ? ' checked' : '') + '> Skip</label>'
            +   '</div>'
            + '</div>';
    }

    function showOptimizePicker() {
        var core = window.bpsCore || {};
        var hasProvider = !!core.has_provider;
        var clickMax = Math.max(1, Math.min(2000, parseInt(/** @type {string} */ (core.click_max), 10) || 50));
        var schedMax = Math.max(1, Math.min(200, parseInt(/** @type {string} */ (core.sched_max), 10) || 10));
        var providerUrl = core.providers_url || ((core.admin_url || '/wp-admin/') + 'admin.php?page=binaryph-seo-settings&tab=ai-search');
        var counts = {
            focus_kw:  parseInt(btn.dataset.missingKw || '0', 10),
            meta_desc: parseInt(btn.dataset.missingDesc || '0', 10),
            seo_title: parseInt(btn.dataset.missingTitle || '0', 10),
            image_alt: parseInt(btn.dataset.missingAlt || '0', 10),
            orphans:   parseInt(btn.dataset.missingOrphans || '0', 10),
        };
        var features = core.opt_features || { focus_kw: 'heuristic', meta_desc: 'heuristic', seo_title: 'heuristic', image_alt: 'heuristic', orphans: 'heuristic' };

        var html = ''
            + '<p class="bps-card-meta" style="margin:0 0 4px">'
            +   '<strong>Heuristic</strong> = instant, free, uses post titles &amp; content. '
            +   '<strong>AI</strong> = scheduled in the background: no waiting, no token spikes.'
            + '</p>'
            + (hasProvider ? '' : '<p class="bps-card-meta" style="color:var(--bps-warning);margin:6px 0 0">No AI provider: AI options disabled. <a href="' + providerUrl + '">Add one →</a></p>')
            + '<div class="bps-feature-list">'
            +   buildFeatureRow('focus_kw',  { hasProvider: hasProvider, counts: counts, features: features })
            +   buildFeatureRow('meta_desc', { hasProvider: hasProvider, counts: counts, features: features })
            +   buildFeatureRow('seo_title', { hasProvider: hasProvider, counts: counts, features: features })
            +   buildFeatureRow('image_alt', { hasProvider: hasProvider, counts: counts, features: features })
            +   buildFeatureRow('orphans',   { hasProvider: hasProvider, counts: counts, features: features })
            + '</div>'
            + '<div style="display:flex;gap:18px;flex-wrap:wrap;align-items:center;margin-top:12px;padding-top:10px;border-top:1px solid var(--bps-divider)">'
            +   '<label style="display:inline-flex;align-items:center;gap:8px;font-size:var(--bps-fs-md)" title="Max posts processed inline this click. Heuristic features only: AI features always go to the daily cron."><strong>Heuristic cap</strong>'
            +     '<input type="number" id="bps-opt-limit" value="' + clickMax + '" min="1" max="2000" style="width:80px"> posts</label>'
            +   '<label style="display:inline-flex;align-items:center;gap:8px;font-size:var(--bps-fs-md)" title="Max API calls per cron run: with catch-up mode on, several runs can happen per day up to the daily limit in Settings. One post can use multiple calls (kw + snippet + title + alt = up to 4 each)."><strong>AI calls / run</strong>'
            +     '<input type="number" id="bps-opt-per-day" value="' + schedMax + '" min="1" max="200" style="width:64px"></label>'
            + '</div>';

        var bodyEl = document.createElement('div');
        bodyEl.innerHTML = html;

        BPS.modal({
            title: 'Optimize my whole site',
            body: bodyEl,
            okLabel: 'Start',
            cancelLabel: 'Cancel',
            onOk: function (close) {
                /** @type {Record<string, string>} */
                var picked = {};
                ['focus_kw','meta_desc','seo_title','image_alt','orphans'].forEach(function (k) {
                    var sel = /** @type {HTMLInputElement} */ (bodyEl.querySelector('input[name="bps-feat-' + k + '"]:checked'));
                    picked[k] = sel ? sel.value : 'off';
                });
                var anyOn = Object.keys(picked).some(function (k) { return picked[k] !== 'off'; });
                if (!anyOn) { BPS.toast('Nothing selected: pick at least one feature.', 'info'); return; }

                var perDayEl = /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-opt-per-day'));
                var limitEl = /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-opt-limit'));
                var perDay = perDayEl ? Math.max(1, Math.min(200, parseInt(perDayEl.value, 10) || 10)) : 10;
                var itemsLimit = limitEl ? Math.max(1, Math.min(2000, parseInt(limitEl.value, 10) || clickMax)) : clickMax;

                // Persist daily AI cap; the start endpoint will register cron + queue features.
                var anyAi = Object.keys(picked).some(function (k) { return picked[k] === 'ai'; });

                close(true);
                if (anyAi) {
                    // Save cap first so the cron's items-per-run is what the user picked here.
                    BPS.rest('/optimize/schedule', { method: 'POST', data: { features: picked, items_per_day: perDay } })
                        .then(function () {
                            if (window.bpsCore) window.bpsCore.opt_features = picked;
                            startRunWithFeatures(picked, itemsLimit);
                        })
                        .catch(function (err) {
                            if (err && err.code === 'no_provider') {
                                BPS.toast(err.message || 'Add an AI provider first', 'error');
                            } else { BPS.restCatch(err); }
                        });
                } else {
                    startRunWithFeatures(picked, itemsLimit);
                }
            },
        });
    }

    // The orphan count is rendered as 0 on first load (the dashboard lazy-loads it via REST
    // because the scan is expensive). If the user clicks Optimize before the lazy fetch
    // completes, our 0 is meaningless. Resolve it asynchronously so the modal's per-feature
    // counts and disable-state are correct.
    function resolveOrphanCount() {
        var lazy = document.querySelector('[data-bps-orphan-lazy]');
        var current = parseInt(btn.dataset.missingOrphans || '0', 10);
        if (!lazy || current > 0) return Promise.resolve(current);
        return BPS.rest('/orphans').then(function (res) {
            var n = (res && typeof res.total === 'number') ? res.total : 0;
            btn.dataset.missingOrphans = String(n);
            return n;
        }).catch(function () { return current; });
    }

    if (btn) {
        btn.addEventListener('click', function () {
            // Busy state while the orphan count resolves - without it a double-click
            // stacked two identical picker modals.
            if (btn.disabled) return;
            btn.disabled = true;
            btn.setAttribute('aria-busy', 'true');
            var releaseBtn = function () { btn.disabled = false; btn.removeAttribute('aria-busy'); };
            var needing = parseInt(btn.dataset.needing || '0', 10);
            resolveOrphanCount().then(function (orphanCount) {
                releaseBtn();
                if (needing === 0 && orphanCount === 0) {
                    BPS.toast(i18n.all_set_nothing || "You're all set: nothing to fix right now.", 'success');
                    return;
                }
                showOptimizePicker();
            }, releaseBtn);
        });
    }

    // ---------- AI mode quick toggle ----------
    var aiToggle = /** @type {HTMLElement} */ (document.querySelector('.bps-ai-toggle'));
    var aiToggleBtn = document.getElementById('bps-ai-toggle-btn');
    /**
     * @param {string} state
     */
    function setToggleState(state) {
        if (!aiToggle) return;
        aiToggle.dataset.state = state;
        if (aiToggleBtn) aiToggleBtn.setAttribute('aria-checked', state === 'on' ? 'true' : 'false');
        var textEl = aiToggle.querySelector('.bps-ai-toggle-text');
        if (textEl) {
            textEl.textContent = state === 'on'
                ? 'On: every feature uses AI on the daily cron'
                : (state === 'mixed'
                    ? 'Mixed: features set individually (use the Optimize picker)'
                    : 'Off: every feature uses heuristic (free, instant)');
        }
    }

    /**
     * @param {string} mode
     * @param {any} prevState
     */
    function applyAiMode(mode, prevState) {
        // mode: 'ai' or 'heuristic'. Server saves features map + reschedules cron.
        var features = { focus_kw: mode, meta_desc: mode, seo_title: mode, image_alt: mode, orphans: mode };
        BPS.rest('/optimize/schedule', { method: 'POST', data: { features: features } })
            .then(function () {
                // Refresh the page-load snapshot - the picker reads it, so leaving it
                // stale used to silently revert the toggle on the next Optimize run.
                if (window.bpsCore) window.bpsCore.opt_features = features;
                setToggleState(mode === 'ai' ? 'on' : 'off');
                BPS.toast(mode === 'ai'
                    ? 'AI mode on: daily cron will use AI for every feature.'
                    : 'AI mode off: every feature switched to heuristic.',
                    'success', 5000);
            })
            .catch(function (err) {
                setToggleState(prevState);
                BPS.toast((err && err.message) || 'Could not save AI mode.', 'error');
            });
    }

    /**
     * @param {null} missingTotal
     * @param {any} prevState
     */
    function showAiWarning(missingTotal, prevState) {
        var counts = {
            kw:      parseInt(btn && btn.dataset.missingKw      || '0', 10),
            desc:    parseInt(btn && btn.dataset.missingDesc    || '0', 10),
            title:   parseInt(btn && btn.dataset.missingTitle   || '0', 10),
            alt:     parseInt(btn && btn.dataset.missingAlt     || '0', 10),
            orphans: parseInt(btn && btn.dataset.missingOrphans || '0', 10),
        };
        // Each post that needs kw + desc consumes ~2 calls; alt/title 1 call each;
        // orphans 1 call each. Rough ceiling for the "this could be a lot" warning.
        var estCalls = (counts.kw * 2) + counts.desc + counts.title + counts.alt + counts.orphans;
        // Always show the warning when flipping ON - the user explicitly asked for it.
        var rows = '';
        if (counts.kw)      rows += '<li>' + counts.kw      + ' missing keyword (≈ ' + (counts.kw * 2)    + ' API calls: needs both keyword + snippet)</li>';
        if (counts.desc)    rows += '<li>' + counts.desc    + ' missing snippet (≈ ' + counts.desc        + ' API calls)</li>';
        if (counts.title)   rows += '<li>' + counts.title   + ' missing SEO title (≈ ' + counts.title     + ' API calls)</li>';
        if (counts.alt)     rows += '<li>' + counts.alt     + ' missing image alt (≈ ' + counts.alt       + ' API calls: vision)</li>';
        if (counts.orphans) rows += '<li>' + counts.orphans + ' orphan pages (≈ ' + counts.orphans         + ' API calls: link suggestions)</li>';
        if (!rows) rows = '<li>No missing items right now: toggling AI on just primes the daily cron for future content.</li>';

        var body = ''
            + '<p><strong>You\'re about to flip every feature to AI.</strong> ' + (estCalls > 0 ? ('Total estimated work: <strong>~' + estCalls.toLocaleString() + ' API calls</strong> against your provider quota.') : '') + '</p>'
            + (estCalls > 0 ? '<div class="bps-ai-cost-warn"><strong>Heads-up:</strong> AI calls cost tokens against your account. Larger sites can burn through a free-tier quota in one batch.<ul>' + rows + '</ul></div>' : '<ul>' + rows + '</ul>')
            + '<p style="margin-top:12px"><strong>Recommended:</strong> use <strong>"Optimize my whole site"</strong> instead of flipping the toggle. It schedules the AI work in batches across daily cron runs: you stay under your provider\'s rate limit, you can mix AI for some features and heuristic for others, and you can pause anytime.</p>';

        var m = BPS.modal({
            title: 'Switch every feature to AI?',
            body: body,
            okLabel: 'Open Optimize picker',
            cancelLabel: 'Cancel',
            onOk: function (close) {
                close(true);
                setToggleState(prevState); // toggle stays as-is - user is going to the picker
                showOptimizePicker();
            },
        });

        // Add a third button so the user can still flip the toggle directly if that's what they want.
        var actions = m.el.querySelector('.bps-modal-actions');
        if (actions) {
            var btnAi = document.createElement('button');
            btnAi.type = 'button';
            btnAi.className = 'bps-btn';
            btnAi.textContent = 'Just enable AI for cron';
            btnAi.addEventListener('click', function () {
                m.close(true);
                applyAiMode('ai', prevState);
            });
            // Insert before the OK button so primary action stays rightmost.
            var okBtn = actions.querySelector('.bps-modal-ok');
            if (okBtn) actions.insertBefore(btnAi, okBtn); else actions.appendChild(btnAi);
        }
    }

    if (aiToggleBtn) {
        aiToggleBtn.addEventListener('click', function () {
            var prev = aiToggle.dataset.state || 'off';
            var hasProvider = aiToggle.dataset.hasProvider === '1';
            // Going TO "off": from 'on' the blanket rewrite is correct, but from 'mixed'
            // it must only downgrade 'ai' features - blanket-writing heuristic used to
            // silently re-enable features the user had explicitly set to Skip.
            if (prev === 'on') {
                applyAiMode('heuristic', prev);
                return;
            }
            if (prev === 'mixed') {
                var saved = (window.bpsCore && window.bpsCore.opt_features) || {};
                /** @type {Record<string, string>} */
                var downgraded = {};
                var allHeuristic = true;
                ['focus_kw', 'meta_desc', 'seo_title', 'image_alt', 'orphans'].forEach(function (k) {
                    var v = saved[k] || 'heuristic';
                    downgraded[k] = (v === 'ai') ? 'heuristic' : v;
                    if (downgraded[k] !== 'heuristic') allHeuristic = false;
                });
                BPS.rest('/optimize/schedule', { method: 'POST', data: { features: downgraded } })
                    .then(function () {
                        if (window.bpsCore) window.bpsCore.opt_features = downgraded;
                        setToggleState(allHeuristic ? 'off' : 'mixed');
                        BPS.toast(i18n.ai_off_kept_skips || 'AI switched off: features you set to Skip stay skipped.', 'success', 5000);
                    })
                    .catch(function (err) {
                        setToggleState(prev);
                        BPS.toast((err && err.message) || (i18n.could_not_save_ai || 'Could not save AI mode.'), 'error');
                    });
                return;
            }
            // Going TO "on": needs a provider, then the cost warning.
            if (!hasProvider) {
                BPS.modal({
                    title: 'Add an AI provider first',
                    body: '<p>You need a configured AI provider before turning AI mode on. Most providers offer a free tier: we have a list with sign-up links.</p>',
                    okLabel: 'Open AI & Search',
                    cancelLabel: 'Not now',
                    onOk: function (close) {
                        var url = (window.bpsCore && window.bpsCore.providers_url) || ((window.bpsCore && window.bpsCore.admin_url) || '/wp-admin/') + 'admin.php?page=binaryph-seo-settings&tab=ai-search';
                        window.location.href = url;
                        close(true);
                    },
                });
                return;
            }
            showAiWarning(null, prev);
        });
    }

    // ---------- Orphan auto-link quick toggle ----------
    var autolinkWrap   = /** @type {HTMLElement} */ (document.querySelector('.bps-autolink-toggle'));
    var autolinkBtn    = document.getElementById('bps-autolink-toggle-btn');
    var autolinkCount  = /** @type {HTMLElement} */ (autolinkWrap ? autolinkWrap.querySelector('.bps-autolink-count') : null);

    /**
     * @param {any} on
     * @param {string | number} count
     */
    function autolinkLabelText(on, count) {
        if (!on) return 'Off: Optimize only caches orphan suggestions (no live fix)';
        if (count === 1) return 'On: each orphan gets a Related: link from 1 source post';
        return 'On: each orphan gets Related: links from ' + count + ' source posts';
    }
    /**
     * @param {boolean} on
     * @param {number} count
     */
    function setAutolinkState(on, count) {
        if (!autolinkWrap) return;
        autolinkWrap.dataset.state = on ? 'on' : 'off';
        if (autolinkBtn) autolinkBtn.setAttribute('aria-checked', on ? 'true' : 'false');
        var textEl = autolinkWrap.querySelector('.bps-ai-toggle-text');
        if (textEl) textEl.textContent = autolinkLabelText(on, count);
        if (autolinkCount) {
            autolinkCount.hidden = !on;
            autolinkCount.dataset.current = String(count);
            autolinkCount.querySelectorAll('.bps-autolink-count-btn').forEach(function (b) {
                b.classList.toggle('is-active', parseInt(/** @type {string} */ (/** @type {HTMLElement} */ (b).dataset.count), 10) === count);
            });
        }
    }
    /**
     * @param {boolean} enabled
     * @param {number} count
     * @param {{ on: any; count: any; }} prevState
     */
    function saveAutolink(enabled, count, prevState) {
        BPS.rest('/optimize/autolink', { method: 'POST', data: { enabled: enabled, count: count } })
            .then(function (res) {
                var on = !!(res && res.enabled);
                var c  = (res && parseInt(res.count, 10) === 3) ? 3 : 1;
                setAutolinkState(on, c);
                if (window.bpsCore) window.bpsCore.autolink = { enabled: on, count: c };
                BPS.toast(on
                    ? ('Auto-link on. Click "Optimize my whole site" to wire ' + c + ' source post' + (c === 1 ? '' : 's') + ' per orphan.')
                    : 'Auto-link off. Existing links stay rendered while the option is on; toggling off hides them.',
                    'success', 5500);
            })
            .catch(function (err) {
                if (prevState) setAutolinkState(prevState.on, prevState.count);
                BPS.toast((err && err.message) || 'Could not save auto-link.', 'error');
            });
    }

    if (autolinkBtn) {
        autolinkBtn.addEventListener('click', function () {
            var prevOn    = autolinkWrap.dataset.state === 'on';
            var prevCount = autolinkCount ? (parseInt(/** @type {string} */ (autolinkCount.dataset.current), 10) || 1) : 1;
            saveAutolink(!prevOn, prevCount, { on: prevOn, count: prevCount });
        });
    }
    if (autolinkCount) {
        autolinkCount.addEventListener('click', function (e) {
            var b = /** @type {HTMLElement} */ (/** @type {HTMLElement} */ (e.target).closest('.bps-autolink-count-btn'));
            if (!b) return;
            var c = parseInt(/** @type {string} */ (b.dataset.count), 10) === 3 ? 3 : 1;
            var prevCount = parseInt(/** @type {string} */ (autolinkCount.dataset.current), 10) || 1;
            if (c === prevCount) return;
            saveAutolink(true, c, { on: true, count: prevCount });
        });
    }

    if (preview) {
        preview.addEventListener('click', function (e) {
            e.preventDefault();
            BPS.rest('/optimize/preview').then(function (rows) {
                var html = '<p>' + (rows.length ? 'These items will be updated:' : 'Nothing missing right now.') + '</p>';
                if (rows.length) {
                    html += '<table class="bps-table"><thead><tr><th>Title</th><th>Will fill</th></tr></thead><tbody>';
                    rows.slice(0, 25).forEach(function (/** @type {{ title: any; post_id: string; fields: any; }} */ r) {
                        html += '<tr><td>' + esc(r.title || '#' + r.post_id) + '</td><td>' + esc((r.fields || []).join(', ')) + '</td></tr>';
                    });
                    html += '</tbody></table>';
                    if (rows.length > 25) html += '<p>...and ' + (rows.length - 25) + ' more.</p>';
                }
                BPS.modal({ title: 'Preview changes', body: html, okLabel: 'Close', cancel: false });
            }).catch(BPS.restCatch);
        });
    }

    // Lazy-load orphan-pages count if the server rendered a placeholder.
    var orphanLazy = document.querySelector('[data-bps-orphan-lazy]');
    if (orphanLazy) {
        BPS.rest('/orphans').then(function (res) {
            // Always prefer the server-supplied total; orphans[] is sliced for the table.
            // Counting orphans[].length here was the source of the dashboard-vs-tools mismatch.
            var count = (res && typeof res.total === 'number') ? res.total
                : ((res && res.orphans && res.orphans.length) || 0);
            var host = document.getElementById('bps-orphan-stat-host');
            if (!host) return;
            var state = count > 0 ? 'warn' : 'ok';
            var href = (window.bpsCore && window.bpsCore.admin_url ? window.bpsCore.admin_url : '') + 'admin.php?page=binaryph-seo-tools&t=orphans';
            var html = '<div class="bps-stat" data-state="' + state + '">' +
                '<div class="bps-stat-value">' + Number(count).toLocaleString() + '</div>' +
                '<div class="bps-stat-label">Orphan pages</div>' +
                (count > 0 ? '<div class="bps-stat-cta"><a href="' + href + '">Fix now →</a></div>' : '') +
                '</div>';
            host.innerHTML = html;
        }).catch(function () {
            var host = document.getElementById('bps-orphan-stat-host');
            if (host) host.innerHTML = '<div class="bps-stat"><div class="bps-stat-value">-</div><div class="bps-stat-label">Orphan pages</div><div class="bps-stat-cta"><span class="bps-card-meta">unavailable</span></div></div>';
        });
    }
})();
