(function () {
    'use strict';
    if (!window.BPS) return;

    var state = { type: 'post', missing: '', search: '', page: 1, per_page: 20, total: 0, pages: 0 };

    function urlParams() {
        var p = new URLSearchParams(window.location.search);
        if (p.get('type')) state.type = p.get('type');
        if (p.get('missing')) state.missing = p.get('missing');
    }

    function escapeHtml(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; });
    }

    function rowTpl(item) {
        return '<tr data-id="' + item.id + '">' +
            '<td><input type="checkbox" class="bps-row-check" aria-label="Select"></td>' +
            '<td><a href="' + escapeHtml(item.edit_link || '#') + '" target="_blank">' + escapeHtml(item.title || '(no title)') + '</a></td>' +
            '<td><input type="text" class="bps-input-kw" value="' + escapeHtml(item.focus_kw) + '" placeholder="—"></td>' +
            '<td><input type="text" class="bps-input-desc" value="' + escapeHtml(item.meta_desc) + '" placeholder="—" maxlength="160"></td>' +
            '<td><span class="bps-pill" data-state="idle"><span class="bps-dot"></span><span class="bps-pill-label">Idle</span></span></td>' +
            '<td><button type="button" class="bps-btn bps-row-generate">Generate</button> <button type="button" class="bps-btn bps-btn-primary bps-row-apply">Apply</button></td>' +
            '</tr>';
    }

    function setPill(row, st, label) {
        var pill = row.querySelector('.bps-pill');
        if (!pill) return;
        pill.dataset.state = st;
        var lbl = pill.querySelector('.bps-pill-label');
        if (lbl) lbl.textContent = label || st.charAt(0).toUpperCase() + st.slice(1);
    }

    function load() {
        var tbody = document.getElementById('bps-content-rows');
        var table = document.getElementById('bps-content-table');
        if (!tbody) return;
        if (table) table.setAttribute('aria-busy', 'true');
        tbody.innerHTML = ''
            + '<tr><td colspan="6" style="padding:0">'
            +   '<div class="bps-progress" role="progressbar" aria-label="Loading"><div class="bps-progress-bar"></div></div>'
            + '</td></tr>'
            + '<tr><td colspan="6" style="padding:14px"><span class="bps-skeleton bps-skeleton-line lg" style="width:40%"></span><span class="bps-skeleton bps-skeleton-line" style="width:75%"></span><span class="bps-skeleton bps-skeleton-line" style="width:55%"></span></td></tr>'
            + '<tr><td colspan="6" style="padding:14px"><span class="bps-skeleton bps-skeleton-line lg" style="width:35%"></span><span class="bps-skeleton bps-skeleton-line" style="width:80%"></span><span class="bps-skeleton bps-skeleton-line" style="width:50%"></span></td></tr>'
            + '<tr><td colspan="6" style="padding:14px"><span class="bps-skeleton bps-skeleton-line lg" style="width:45%"></span><span class="bps-skeleton bps-skeleton-line" style="width:70%"></span><span class="bps-skeleton bps-skeleton-line" style="width:60%"></span></td></tr>';
        BPS.rest('/content?type=' + encodeURIComponent(state.type) + '&missing=' + encodeURIComponent(state.missing) + '&page=' + state.page + '&per_page=' + state.per_page + '&search=' + encodeURIComponent(state.search))
            .then(function (res) {
                state.total = res.total; state.pages = res.pages;
                if (!res.items.length) {
                    tbody.innerHTML = '<tr><td colspan="6"><div class="bps-empty"><h3>You are all caught up</h3><p>No matching content found. Try a different filter.</p></div></td></tr>';
                } else {
                    tbody.innerHTML = res.items.map(rowTpl).join('');
                }
                var pg = document.getElementById('bps-pagination');
                if (pg) pg.textContent = res.total + ' items · page ' + state.page + ' of ' + Math.max(1, state.pages);
                if (table) table.setAttribute('aria-busy', 'false');
            })
            .catch(function (e) { if (table) table.setAttribute('aria-busy', 'false'); BPS.toast(e.message || 'Failed to load', 'error'); });
    }

    function generateRow(row) {
        var id = row.dataset.id;
        setPill(row, 'generating', 'Generating');
        var mode = (window.bpsCore && window.bpsCore.opt_mode) || 'heuristic';
        return BPS.rest('/posts/' + id + '/regenerate', { method: 'POST', data: { field: 'focus_kw', mode: mode } })
            .then(function (r) {
                // The REST endpoint silently downgrades AI → heuristic when no provider is
                // configured, and now reports it via `r.downgraded` + settings_url so the
                // user knows AI didn't actually run. Show the modal once per session.
                if (r && r.downgraded && !window.__bps_no_provider_warned) {
                    window.__bps_no_provider_warned = true;
                    BPS.modal({
                        title: 'Add an AI provider for AI mode',
                        body: '<p>You picked AI mode but no provider is configured, so this row was filled with the heuristic instead. Add a provider to use AI.</p>',
                        okLabel: 'Open settings',
                        cancelLabel: 'Keep heuristic',
                        onOk: function (close) { window.location.href = r.settings_url; close(true); },
                    });
                }
                if (r.ok) {
                    row.querySelector('.bps-input-kw').value = r.value;
                    setPill(row, r.downgraded ? 'idle' : 'ready', r.downgraded ? 'Heuristic' : 'Ready');
                    return true;
                }
                setPill(row, 'failed', 'Failed');
                return false;
            })
            .catch(function () { setPill(row, 'failed', 'Failed'); return false; });
    }

    function applyRow(row) {
        var id = row.dataset.id;
        var kw = row.querySelector('.bps-input-kw').value.trim();
        var desc = row.querySelector('.bps-input-desc').value.trim();
        setPill(row, 'saving', 'Saving');
        var p = Promise.resolve();
        if (kw)   p = p.then(function () { return BPS.rest('/posts/' + id + '/save', { method: 'POST', data: { field: 'focus_kw', value: kw } }); });
        if (desc) p = p.then(function () { return BPS.rest('/posts/' + id + '/save', { method: 'POST', data: { field: 'meta_desc', value: desc } }); });
        return p.then(function () { setPill(row, 'saved', 'Saved'); return true; })
                .catch(function (e) { setPill(row, 'failed', 'Failed'); BPS.toast(e.message || 'Save failed', 'error'); return false; });
    }

    document.addEventListener('change', function (e) {
        if (e.target.id === 'bps-type') { state.type = e.target.value; state.page = 1; load(); }
        if (e.target.id === 'bps-missing') { state.missing = e.target.value; state.page = 1; load(); }
        if (e.target.id === 'bps-per-page') { state.per_page = parseInt(e.target.value, 10) || 20; state.page = 1; load(); }
        if (e.target.id === 'bps-select-all') {
            document.querySelectorAll('.bps-row-check').forEach(function (cb) { cb.checked = e.target.checked; });
        }
    });

    var searchTimer = null;
    document.addEventListener('input', function (e) {
        if (e.target.id === 'bps-search') {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(function () { state.search = e.target.value; state.page = 1; load(); }, 300);
        }
    });

    var bulk = { running: false, finished: false, cancelled: false, ok: 0, total: 0 };

    function showBulkProgress(label) {
        var host = document.getElementById('bps-bulk-progress');
        if (!host) return;
        host.hidden = false;
        var bar = host.querySelector('.bps-progress-bar');
        var pr  = host.querySelector('.bps-progress');
        if (bar) bar.style.width = '0%';
        if (pr)  pr.setAttribute('aria-valuenow', '0');
        var lbl = document.getElementById('bps-bulk-progress-label');
        if (lbl) lbl.textContent = label || 'Working…';
        var stop = document.getElementById('bps-bulk-cancel');
        if (stop) { stop.disabled = false; stop.textContent = 'Stop'; }
    }

    function updateBulkProgress(done, total, label) {
        var host = document.getElementById('bps-bulk-progress');
        if (!host) return;
        var pct = total ? Math.round((done / total) * 100) : 0;
        var bar = host.querySelector('.bps-progress-bar');
        var pr  = host.querySelector('.bps-progress');
        if (bar) bar.style.width = pct + '%';
        if (pr)  pr.setAttribute('aria-valuenow', pct);
        var lbl = document.getElementById('bps-bulk-progress-label');
        if (lbl) lbl.textContent = (label ? label + ' · ' : '') + done + ' / ' + total + ' · ' + pct + '%';
    }

    function hideBulkProgress() {
        var host = document.getElementById('bps-bulk-progress');
        if (host) host.hidden = true;
    }

    function finishBulk(message, type) {
        if (bulk.finished) return;
        bulk.finished = true;
        bulk.running = false;
        hideBulkProgress();
        if (message) BPS.toast(message, type || 'info');
    }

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
                    finishBulk('Stopped — ' + bulk.ok + ' / ' + rows.length + ' done', 'info');
                } else {
                    var type = fail === 0 ? 'success' : (bulk.ok === 0 ? 'error' : 'warning');
                    finishBulk(finishMsg + ' ' + bulk.ok + ' / ' + rows.length + (fail ? ' (' + fail + ' failed)' : ''), type);
                }
                return;
            }
            updateBulkProgress(i, rows.length, label);
            perRowFn(rows[i]).then(function (success) {
                if (success) bulk.ok++; else fail++;
                if (bulk.finished) return;
                updateBulkProgress(i + 1, rows.length, label);
                setTimeout(function () { next(i + 1); }, 100);
            });
        })(0);
    }

    document.addEventListener('click', function (e) {
        // Guard against clicks landing on non-element nodes (text nodes have no closest/classList).
        var node = e.target;
        if (!node || node.nodeType !== 1) return;

        var genBtn = node.closest('.bps-row-generate');
        if (genBtn) {
            genBtn.disabled = true;
            generateRow(genBtn.closest('tr')).finally(function(){ genBtn.disabled = false; });
            return;
        }
        var applyBtn = node.closest('.bps-row-apply');
        if (applyBtn) {
            applyBtn.disabled = true;
            applyRow(applyBtn.closest('tr')).finally(function(){ applyBtn.disabled = false; });
            return;
        }
        if (node.id === 'bps-bulk-cancel') {
            if (!bulk.running || bulk.finished) return;
            bulk.cancelled = true;
            node.disabled = true;
            node.textContent = 'Stopping…';
            // Surface stopped state IMMEDIATELY — in-flight row will resolve into a no-op.
            finishBulk('Stopped — ' + bulk.ok + ' / ' + bulk.total + ' done', 'info');
        }
        if (node.id === 'bps-bulk-generate') {
            if (bulk.running) return BPS.toast('A bulk action is already running', 'warning');
            var rows = Array.from(document.querySelectorAll('.bps-row-check:checked')).map(function (cb) { return cb.closest('tr'); });
            if (!rows.length) return BPS.toast('Select rows first', 'warning');
            runBulk('Generating', rows, generateRow, 'Generated');
        }
        if (node.id === 'bps-bulk-apply') {
            if (bulk.running) return BPS.toast('A bulk action is already running', 'warning');
            var rows2 = Array.from(document.querySelectorAll('.bps-row-check:checked')).map(function (cb) { return cb.closest('tr'); });
            if (!rows2.length) return BPS.toast('Select rows first', 'warning');
            runBulk('Saving', rows2, applyRow, 'Saved');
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
