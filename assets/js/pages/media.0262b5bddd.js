(function () {
    'use strict';
    if (!window.BPS) return;

    var btn = /** @type {HTMLInputElement} */ (document.getElementById('bps-media-bulk'));
    if (!btn) return;

    /**
     * @param {string} url
     * @param {Record<string, string | number | boolean | undefined>} data
     * @param {{ signal?: AbortSignal, keepalive?: boolean }} [opts]
     */
    function postFormUrlEncoded(url, data, opts) {
        var body = Object.keys(data).map(function (k) {
            return encodeURIComponent(k) + '=' + encodeURIComponent(/** @type {string | number | boolean} */ (data[k]));
        }).join('&');
        /** @type {RequestInit} */
        var init = {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body
        };
        if (opts && opts.keepalive) init.keepalive = true;
        if (opts && opts.signal)    init.signal    = opts.signal;
        return fetch(url, init).then(function (r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
        });
    }

    /**
     * @param {{ keepalive?: boolean }} [opts]
     */
    function sendCancel(opts) {
        return postFormUrlEncoded(/** @type {string} */ (/** @type {BpsCoreData} */ (window.bpsCore).ajax_url), {
            action: 'bps_media_alt_cancel',
            nonce: /** @type {BpsCoreData} */ (window.bpsCore).ajax_nonce
        }, opts || {});
    }

    /** @type {{ running: boolean, finished: boolean, processed: number, totalMissing?: number, mode?: string, abort: AbortController | null }} */
    var state = { running: false, finished: false, processed: 0, abort: null };

    // Safety belt: refresh/navigate also tells server to halt next batch.
    window.addEventListener('beforeunload', function () {
        if (state.running && !state.finished) {
            try { sendCancel({ keepalive: true }); } catch (e) {}
        }
    });

    function selectedMode() {
        var picked = /** @type {HTMLInputElement} */ (document.querySelector('input[name="bps-media-mode"]:checked'));
        return picked ? picked.value : 'heuristic';
    }

    btn.addEventListener('click', function () {
        if (state.running) return;
        state.running = true;
        state.finished = false;
        state.processed = 0;
        state.totalMissing = 0;
        state.mode = selectedMode();
        state.abort = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        btn.disabled = true;

        var host = /** @type {HTMLElement} */ (document.getElementById('bps-media-progress'));
        host.innerHTML = ''
            + '<div style="display:flex;align-items:baseline;justify-content:space-between;gap:12px;margin-bottom:8px;flex-wrap:wrap">'
            +   '<strong style="font-size:14px">Filling alt text…</strong>'
            +   '<span id="bps-media-meta" style="font-size:18px;font-weight:600;color:var(--bps-text);font-variant-numeric:tabular-nums">0 / -</span>'
            + '</div>'
            + '<div class="bps-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">'
            +   '<div class="bps-progress-bar" style="width:0%"></div>'
            + '</div>'
            + '<div style="display:flex;align-items:center;gap:12px;margin-top:10px;flex-wrap:wrap">'
            +   '<span class="bps-card-meta" id="bps-media-sub">Only images missing alt text are processed.</span>'
            +   '<span class="bps-spacer" style="flex:1"></span>'
            +   '<button type="button" class="bps-btn bps-btn-danger" id="bps-media-cancel">Stop</button>'
            + '</div>';

        var cancelBtn = /** @type {HTMLInputElement} */ (document.getElementById('bps-media-cancel'));
        cancelBtn.addEventListener('click', function () {
            if (state.finished) return;
            cancelBtn.disabled = true;
            cancelBtn.textContent = 'Stopping…';
            // Tell the server (fire-and-forget) so background batches halt.
            sendCancel().catch(function () {});
            // Abort any in-flight step so we don't keep spinning.
            if (state.abort) try { state.abort.abort(); } catch (e) {}
            // Surface the stopped state IMMEDIATELY - don't wait for in-flight to come back.
            var denom = state.totalMissing ? (' / ' + state.totalMissing) : '';
            finish('Stopped: ' + state.processed + denom + ' alt texts added so far.', 'info');
        });

        /**
         * @param {boolean} first
         */
        function step(first) {
            if (state.finished) return;
            postFormUrlEncoded(/** @type {string} */ (/** @type {BpsCoreData} */ (window.bpsCore).ajax_url), {
                action: 'bps_media_alt_step',
                nonce: /** @type {BpsCoreData} */ (window.bpsCore).ajax_nonce,
                mode:  state.mode || 'heuristic',
                reset: first ? 1 : 0
            }, { signal: state.abort ? state.abort.signal : undefined }).then(function (res) {
                if (state.finished) return;
                if (!res || !res.success) {
                    BPS.toast(res && res.data ? res.data : 'Failed', 'error');
                    finish(null);
                    return;
                }
                var data = res.data || {};
                state.processed += data.done || 0;

                // Lock the denominator: the count of images that were missing alt text
                // when the run started - NOT the total image count.
                if (!state.totalMissing) {
                    state.totalMissing = data.missing_initial || (state.processed + (data.remaining || 0)) || 0;
                }
                var total = state.totalMissing;
                var pct = total ? Math.round((state.processed / total) * 100) : 100;

                var bar = /** @type {HTMLElement} */ (host.querySelector('.bps-progress-bar'));
                var pr  = host.querySelector('.bps-progress');
                if (bar) bar.style.width = pct + '%';
                if (pr)  pr.setAttribute('aria-valuenow', String(pct));

                var metaEl = document.getElementById('bps-media-meta');
                if (metaEl) metaEl.textContent = state.processed + ' / ' + total + '  ·  ' + pct + '%';

                if (data.cancelled) {
                    finish('Stopped: ' + state.processed + ' / ' + total + ' alt texts added.', 'info');
                    return;
                }
                if (data.remaining > 0 && (data.done || 0) > 0) {
                    // 750ms gap between batches matches the optimizer pacing - easier on shared-hosting DBs.
                    setTimeout(step, 750);
                } else if (data.remaining > 0) {
                    // The batch made zero progress with items left (e.g. images with no
                    // title and a missing file) - don't claim success for unprocessed items.
                    BPS.toast('Stopped: ' + state.processed + ' added, ' + data.remaining + ' image' + (data.remaining === 1 ? '' : 's') + ' could not be processed automatically.', 'warning', 6000);
                    finish(null, null, true);
                } else {
                    BPS.toast(data.dry_run
                        ? 'Done: ' + state.processed + ' alt texts staged (dry-run mode, nothing applied)'
                        : 'Done: ' + state.processed + ' alt texts added', 'success');
                    finish(null, null, true);
                }
            }).catch(function (e) {
                // Ignore aborts triggered by the cancel button - finish() already ran.
                if (e && (e.name === 'AbortError' || e.code === 20)) return;
                if (state.finished) return;
                BPS.toast(e.message || 'Network error', 'error');
                finish(null);
            });
        }

        /**
         * @param {string | null} message
         * @param {string | null | undefined} [toastType]
         * @param {boolean | undefined} [reload]
         */
        function finish(message, toastType, reload) {
            if (state.finished) return;
            state.finished = true;
            state.running = false;
            btn.disabled = false;
            if (message) BPS.toast(message, toastType || 'info');
            if (reload) setTimeout(function () { window.location.reload(); }, 1200);
        }

        step(true);
    });
})();
