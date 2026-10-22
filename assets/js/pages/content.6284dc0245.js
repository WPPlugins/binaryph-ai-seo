(function () {
    'use strict';
    if (!window.BPS) return;

    var i18n = (window.bpsCore && window.bpsCore.i18n) || {};

    var state = { type: 'post', missing: '', search: '', page: 1, per_page: 20, total: 0, pages: 0 };

    function urlParams() {
        var p = new URLSearchParams(window.location.search);
        if (p.get('type')) state.type = /** @type {string} */ (p.get('type'));
        if (p.get('missing')) state.missing = /** @type {string} */ (p.get('missing'));
    }

    /**
     * @param {string | null} s
     */
    function escapeHtml(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (/** @type {string} */ c) { return /** @type {Record<string, string>} */ ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; });
    }

    /**
     * @param {{ id: string; edit_link: any; title: any; focus_kw: any; meta_desc: any; }} item
     */
    function rowTpl(item) {
        return '<tr data-id="' + item.id + '">' +
            '<td><input type="checkbox" class="bps-row-check" aria-label="' + escapeHtml(i18n.select_row || 'Select') + '"></td>' +
            '<td><a href="' + escapeHtml(item.edit_link || '#') + '" target="_blank">' + escapeHtml(item.title || (i18n.no_title || '(no title)')) + '</a></td>' +
            '<td><input type="text" class="bps-input-kw" value="' + escapeHtml(item.focus_kw) + '" placeholder="-"></td>' +
            '<td><input type="text" class="bps-input-desc" value="' + escapeHtml(item.meta_desc) + '" placeholder="-" maxlength="160"></td>' +
            '<td><span class="bps-pill" data-state="idle"><span class="bps-dot"></span><span class="bps-pill-label">' + escapeHtml(i18n.idle || 'Idle') + '</span></span></td>' +
            '<td><button type="button" class="bps-btn bps-row-generate">' + escapeHtml(i18n.generate || 'Generate') + '</button> <button type="button" class="bps-btn bps-btn-primary bps-row-apply">' + escapeHtml(i18n.apply || 'Apply') + '</button></td>' +
            '</tr>';
    }

    /**
     * @param {HTMLElement} row
     * @param {string} st
     * @param {string} label
     */
    function setPill(row, st, label) {
        var pill = /** @type {HTMLElement} */ (row.querySelector('.bps-pill'));
        if (!pill) return;
        pill.dataset.state = st;
        var lbl = pill.querySelector('.bps-pill-label');
        if (lbl) lbl.textContent = label || st.charAt(0).toUpperCase() + st.slice(1);
    }

    function load() {
        var tbody = /** @type {HTMLElement} */ (document.getElementById('bps-content-rows'));
        var table = document.getElementById('bps-content-table');
        if (!tbody) return;
        if (table) table.setAttribute('aria-busy', 'true');
        tbody.innerHTML = ''
            + '<tr><td colspan="6" style="padding:0">'
            +   '<div class="bps-progress" role="progressbar" aria-label="' + escapeHtml(i18n.loading || 'Loading') + '"><div class="bps-progress-bar"></div></div>'
            + '</td></tr>'
            + '<tr><td colspan="6" style="padding:14px"><span class="bps-skeleton bps-skeleton-line lg" style="width:40%"></span><span class="bps-skeleton bps-skeleton-line" style="width:75%"></span><span class="bps-skeleton bps-skeleton-line" style="width:55%"></span></td></tr>'
            + '<tr><td colspan="6" style="padding:14px"><span class="bps-skeleton bps-skeleton-line lg" style="width:35%"></span><span class="bps-skeleton bps-skeleton-line" style="width:80%"></span><span class="bps-skeleton bps-skeleton-line" style="width:50%"></span></td></tr>'
            + '<tr><td colspan="6" style="padding:14px"><span class="bps-skeleton bps-skeleton-line lg" style="width:45%"></span><span class="bps-skeleton bps-skeleton-line" style="width:70%"></span><span class="bps-skeleton bps-skeleton-line" style="width:60%"></span></td></tr>';
        BPS.rest('/content?type=' + encodeURIComponent(state.type) + '&missing=' + encodeURIComponent(state.missing) + '&page=' + state.page + '&per_page=' + state.per_page + '&search=' + encodeURIComponent(state.search))
            .then(function (res) {
                state.total = res.total; state.pages = res.pages;
                if (!res.items.length) {
                    tbody.innerHTML = '<tr><td colspan="6"><div class="bps-empty"><h3>' + escapeHtml(i18n.all_caught_up_title || 'You are all caught up') + '</h3><p>' + escapeHtml(i18n.all_caught_up_body || 'No matching content found. Try a different filter.') + '</p></div></td></tr>';
                } else {
                    tbody.innerHTML = res.items.map(rowTpl).join('');
                }
                var pg = document.getElementById('bps-pagination');
                if (pg) {
                    var maxPages = Math.max(1, state.pages);
                    var pgLabel = (i18n.pagination_label || '%total% items · page %page% of %pages%')
                        .replace('%total%', res.total)
                        .replace('%page%', String(state.page))
                        .replace('%pages%', String(maxPages));
                    pg.innerHTML = '<button type="button" class="bps-btn" id="bps-page-prev" aria-label="' + escapeHtml(i18n.prev_page || 'Previous page') + '"' + (state.page <= 1 ? ' disabled' : '') + '>&lsaquo;</button> '
                        + '<span>' + escapeHtml(pgLabel) + '</span> '
                        + '<button type="button" class="bps-btn" id="bps-page-next" aria-label="' + escapeHtml(i18n.next_page || 'Next page') + '"' + (state.page >= maxPages ? ' disabled' : '') + '>&rsaquo;</button>';
                }
                if (table) table.setAttribute('aria-busy', 'false');
            })
            .catch(function (e) {
                if (table) table.setAttribute('aria-busy', 'false');
                tbody.innerHTML = '<tr><td colspan="6"><div class="bps-empty"><h3>' + escapeHtml(i18n.load_failed_title || 'Could not load content') + '</h3><p>' + escapeHtml(i18n.load_failed_body || 'Check your connection and reload the page.') + '</p></div></td></tr>';
                BPS.toast(e.message || (i18n.load_failed || 'Failed to load'), 'error');
            });
    }

    /**
     * @param {HTMLElement} row
     */
    function generateRow(row) {
        var id = row.dataset.id;
        setPill(row, 'generating', i18n.generating || 'Generating');
        var mode = (window.bpsCore && window.bpsCore.opt_mode) || 'heuristic';
        var kwInput = /** @type {HTMLInputElement} */ (row.querySelector('.bps-input-kw'));
        var descInput = /** @type {HTMLInputElement} */ (row.querySelector('.bps-input-desc'));
        var downgraded = false;

        /**
         * @param {{ downgraded: any; settings_url: string; }} r
         */
        function warnDowngrade(r) {
            // The REST endpoint silently downgrades AI → heuristic when no provider is
            // configured, and now reports it via `r.downgraded` + settings_url so the
            // user knows AI didn't actually run. Show the modal once per session.
            if (r && r.downgraded) downgraded = true;
            if (r && r.downgraded && !window.__bps_no_provider_warned) {
                window.__bps_no_provider_warned = true;
                BPS.modal({
                    title: i18n.no_provider_title || 'Add an AI provider for AI mode',
                    body: '<p>' + escapeHtml(i18n.no_provider_body || 'You picked AI mode but no provider is configured, so this row was filled with the heuristic instead. Add a provider to use AI.') + '</p>',
                    okLabel: i18n.open_settings || 'Open settings',
                    cancelLabel: i18n.keep_heuristic || 'Keep heuristic',
                    onOk: function (close) { window.location.href = r.settings_url; close(true); },
                });
            }
        }

        // Generate fills BOTH columns the row exposes: focus keyword, then the search
        // snippet when its input is still empty. (Earlier versions only generated the
        // keyword, so "Missing snippet → Fix now → Generate" never fixed the snippet.)
        return BPS.rest('/posts/' + id + '/regenerate', { method: 'POST', data: { field: 'focus_kw', mode: mode } })
            .then(function (r) {
                warnDowngrade(r);
                var kwOk = !!(r && r.ok);
                if (kwOk && kwInput) kwInput.value = r.value;
                var needDesc = descInput && !descInput.value.trim();
                if (!needDesc) {
                    setPill(row, kwOk ? (downgraded ? 'idle' : 'ready') : 'failed', kwOk ? (downgraded ? (i18n.heuristic || 'Heuristic') : (i18n.ready || 'Ready')) : (i18n.failed || 'Failed'));
                    return kwOk;
                }
                return BPS.rest('/posts/' + id + '/regenerate', { method: 'POST', data: { field: 'meta_desc', mode: mode } })
                    .then(function (r2) {
                        warnDowngrade(r2);
                        var descOk = !!(r2 && r2.ok);
                        if (descOk && descInput) descInput.value = r2.value;
                        var anyOk = kwOk || descOk;
                        setPill(row, anyOk ? (downgraded ? 'idle' : 'ready') : 'failed', anyOk ? (downgraded ? (i18n.heuristic || 'Heuristic') : (i18n.ready || 'Ready')) : (i18n.failed || 'Failed'));
                        return anyOk;
                    });
            })
            .catch(function () { setPill(row, 'failed', i18n.failed || 'Failed'); return false; });
    }

    /**
     * @param {HTMLElement} row
     */
    function applyRow(row) {
        var id = row.dataset.id;
        var kw = /** @type {HTMLInputElement} */ (row.querySelector('.bps-input-kw')).value.trim();
        var desc = /** @type {HTMLInputElement} */ (row.querySelector('.bps-input-desc')).value.trim();
        setPill(row, 'saving', i18n.saving || 'Saving');
        var p = Promise.resolve();
        if (kw)   p = p.then(function () { return BPS.rest('/posts/' + id + '/save', { method: 'POST', data: { field: 'focus_kw', value: kw } }); });
        if (desc) p = p.then(function () { return BPS.rest('/posts/' + id + '/save', { method: 'POST', data: { field: 'meta_desc', value: desc } }); });
        return p.then(function () { setPill(row, 'saved', i18n.saved || 'Saved'); return true; })
                .catch(function (e) { setPill(row, 'failed', i18n.failed || 'Failed'); BPS.toast(e.message || (i18n.save_failed || 'Save failed'), 'error'); return false; });
    }

    document.addEventListener('change', function (e) {
        if (/** @type {HTMLElement} */ (e.target).id === 'bps-type') { state.type = /** @type {HTMLInputElement} */ (e.target).value; state.page = 1; load(); }
        if (/** @type {HTMLElement} */ (e.target).id === 'bps-missing') { state.missing = /** @type {HTMLInputElement} */ (e.target).value; state.page = 1; load(); }
        if (/** @type {HTMLElement} */ (e.target).id === 'bps-per-page') { state.per_page = parseInt(/** @type {HTMLInputElement} */ (e.target).value, 10) || 20; state.page = 1; load(); }
        if (/** @type {HTMLElement} */ (e.target).id === 'bps-select-all') {
            document.querySelectorAll('.bps-row-check').forEach(function (cb) { /** @type {HTMLInputElement} */ (cb).checked = /** @type {HTMLInputElement} */ (e.target).checked; });
        }
    });

    /**
     * @type {number | null | undefined}
     */
    /** @type {number | undefined} */
    var searchTimer;
    document.addEventListener('input', function (e) {
        if (/** @type {HTMLElement} */ (e.target).id === 'bps-search') {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(function () { state.search = /** @type {HTMLInputElement} */ (e.target).value; state.page = 1; load(); }, 300);
        }
    });

    var bulk = { running: false, finished: false, cancelled: false, ok: 0, total: 0 };

    /**
     * @param {string} label
     */
    function showBulkProgress(label) {
        var host = document.getElementById('bps-bulk-progress');
        if (!host) return;
        host.hidden = false;
        var bar = /** @type {HTMLElement} */ (host.querySelector('.bps-progress-bar'));
        var pr  = host.querySelector('.bps-progress');
        if (bar) bar.style.width = '0%';
        if (pr)  pr.setAttribute('aria-valuenow', '0');
        var lbl = document.getElementById('bps-bulk-progress-label');
        if (lbl) lbl.textContent = label || (i18n.working || 'Working…');
        var stop = /** @type {HTMLInputElement} */ (document.getElementById('bps-bulk-cancel'));
        if (stop) { stop.disabled = false; stop.textContent = i18n.stop || 'Stop'; }
    }

    /**
     * @param {number} done
     * @param {number} total
     * @param {string} label
     */
    function updateBulkProgress(done, total, label) {
        var host = document.getElementById('bps-bulk-progress');
        if (!host) return;
        var pct = total ? Math.round((done / total) * 100) : 0;
        var bar = /** @type {HTMLElement} */ (host.querySelector('.bps-progress-bar'));
        var pr  = host.querySelector('.bps-progress');
        if (bar) bar.style.width = pct + '%';
        if (pr)  pr.setAttribute('aria-valuenow', String(pct));
        var lbl = document.getElementById('bps-bulk-progress-label');
        if (lbl) lbl.textContent = (label ? label + ' · ' : '') + done + ' / ' + total + ' · ' + pct + '%';
    }

    function hideBulkProgress() {
        var host = document.getElementById('bps-bulk-progress');
        if (host) host.hidden = true;
    }

    /**
     * @param {string} message
     * @param {string} type
     */
    function finishBulk(message, type) {
        if (bulk.finished) return;
        bulk.finished = true;
        bulk.running = false;
        hideBulkProgress();
        if (message) BPS.toast(message, type || 'info');
    }

    /**
     * @param {string} label
     * @param {string | any[]} rows
     * @param {(row: HTMLElement) => Promise<boolean>} perRowFn
     * @param {string} finishMsg
     */
    function runBulk(label, rows, perRowFn, finishMsg) {
        bulk.running = true;
        bulk.finished = false;
        bulk.cancelled = false;
        bulk.ok = 0;
        bulk.total = rows.length;
        showBulkProgress(label);
        var fail = 0;
        (function next(i) {
            if (bulk.finished) return; // cancel already finalised
            if (bulk.cancelled || i >= rows.length) {
                if (bulk.cancelled) {
                    finishBulk((i18n.bulk_stopped || 'Stopped: %done% / %total% done').replace('%done%', String(bulk.ok)).replace('%total%', String(rows.length)), 'info');
                } else {
                    var type = fail === 0 ? 'success' : (bulk.ok === 0 ? 'error' : 'warning');
                    finishBulk(finishMsg + ' ' + bulk.ok + ' / ' + rows.length + (fail ? (i18n.bulk_failed_suffix || ' (%n% failed)').replace('%n%', String(fail)) : ''), type);
                }
                return;
            }
            updateBulkProgress(i, rows.length, label);
            perRowFn(rows[i]).then(function (/** @type {any} */ success) {
                if (success) bulk.ok++; else fail++;
                if (bulk.finished) return;
                updateBulkProgress(i + 1, rows.length, label);
                setTimeout(function () { next(i + 1); }, 100);
            });
        })(0);
    }

    document.addEventListener('click', function (e) {
        // Guard against clicks landing on non-element nodes (text nodes have no closest/classList).
        var node = /** @type {HTMLInputElement} */ (e.target);
        if (!node || node.nodeType !== 1) return;

        var genBtn = /** @type {HTMLInputElement} */ (node.closest('.bps-row-generate'));
        if (genBtn) {
            genBtn.disabled = true;
            generateRow(/** @type {HTMLElement} */ (genBtn.closest('tr'))).finally(function(){ genBtn.disabled = false; });
            return;
        }
        var applyBtn = /** @type {HTMLInputElement} */ (node.closest('.bps-row-apply'));
        if (applyBtn) {
            applyBtn.disabled = true;
            applyRow(/** @type {HTMLElement} */ (applyBtn.closest('tr'))).finally(function(){ applyBtn.disabled = false; });
            return;
        }
        var prevBtn = node.closest('#bps-page-prev');
        if (prevBtn) {
            if (state.page > 1) { state.page--; load(); }
            return;
        }
        var nextBtn = node.closest('#bps-page-next');
        if (nextBtn) {
            if (state.page < Math.max(1, state.pages)) { state.page++; load(); }
            return;
        }
        if (node.id === 'bps-bulk-cancel') {
            if (!bulk.running || bulk.finished) return;
            bulk.cancelled = true;
            node.disabled = true;
            node.textContent = i18n.stopping || 'Stopping…';
            // Surface stopped state IMMEDIATELY - in-flight row will resolve into a no-op.
            finishBulk((i18n.bulk_stopped || 'Stopped: %done% / %total% done').replace('%done%', String(bulk.ok)).replace('%total%', String(bulk.total)), 'info');
        }
        if (node.id === 'bps-bulk-generate') {
            if (bulk.running) return BPS.toast(i18n.bulk_already_running || 'A bulk action is already running', 'warning');
            var rows = Array.from(document.querySelectorAll('.bps-row-check:checked')).map(function (cb) { return cb.closest('tr'); });
            if (!rows.length) return BPS.toast(i18n.select_rows_first || 'Select rows first', 'warning');
            runBulk(i18n.generating || 'Generating', rows, generateRow, i18n.generated || 'Generated');
        }
        if (node.id === 'bps-bulk-apply') {
            if (bulk.running) return BPS.toast(i18n.bulk_already_running || 'A bulk action is already running', 'warning');
            var rows2 = Array.from(document.querySelectorAll('.bps-row-check:checked')).map(function (cb) { return cb.closest('tr'); });
            if (!rows2.length) return BPS.toast(i18n.select_rows_first || 'Select rows first', 'warning');
            runBulk(i18n.saving || 'Saving', rows2, applyRow, i18n.saved || 'Saved');
        }
    });

    window.addEventListener('beforeunload', function (e) {
        if (bulk.running) {
            bulk.cancelled = true;
        }
    });

    urlParams();
    document.addEventListener('DOMContentLoaded', load);
    if (document.readyState !== 'loading') load();
})();
