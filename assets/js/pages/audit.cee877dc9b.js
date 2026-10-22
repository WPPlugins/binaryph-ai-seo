(function () {
    'use strict';
    if (!window.BPS) return;

    var i18n = (window.bpsCore && window.bpsCore.i18n) || {};

    var state = { field: '', source: '', search: '', page: 1, per_page: 20, total: 0, pages: 0 };

    /**
     * @param {string | null} s
     */
    function escapeHtml(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (/** @type {string} */ c) { return /** @type {Record<string, string>} */ ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; });
    }

    /**
     * @param {{ edit_link: any; title: any; source: any; dryrun: any; when: any; when_rel: string; field: any; old_excerpt: any; new_excerpt: any; }} item
     */
    function rowTpl(item) {
        var itemCell = item.edit_link
            ? '<a href="' + escapeHtml(item.edit_link) + '">' + escapeHtml(item.title) + '</a>'
            : escapeHtml(item.title);
        var sourcePill = '<span class="bps-pill bps-audit-source" data-source="' + escapeHtml(item.source) + '">' + escapeHtml(item.source) + '</span>'
            + (item.dryrun ? ' <span class="bps-pill" data-state="idle">' + escapeHtml(i18n.dry_run || 'dry-run') + '</span>' : '');
        return '<tr>' +
            '<td><span title="' + escapeHtml(item.when) + '">' + escapeHtml((i18n.time_ago || '%s ago').replace('%s', item.when_rel)) + '</span></td>' +
            '<td>' + itemCell + '</td>' +
            '<td><span class="bps-pill bps-audit-field" data-field="' + escapeHtml(item.field) + '">' + escapeHtml(item.field) + '</span></td>' +
            '<td><code>' + escapeHtml(item.old_excerpt) + '</code></td>' +
            '<td><code>' + escapeHtml(item.new_excerpt) + '</code></td>' +
            '<td>' + sourcePill + '</td>' +
            '</tr>';
    }

    // Monotonic token: overlapping requests (fast filter clicks + a slow search) can
    // resolve out of order - only the latest request may paint the table.
    var loadSeq = 0;

    function load() {
        var tbody = /** @type {HTMLElement} */ (document.getElementById('bps-audit-rows'));
        var table = document.getElementById('bps-audit-table');
        if (!tbody) return;
        var mySeq = ++loadSeq;
        if (table) table.setAttribute('aria-busy', 'true');
        tbody.innerHTML = ''
            + '<tr><td colspan="6" style="padding:0">'
            +   '<div class="bps-progress" role="progressbar" aria-label="' + escapeHtml(i18n.loading || 'Loading') + '"><div class="bps-progress-bar"></div></div>'
            + '</td></tr>'
            + '<tr><td colspan="6" style="padding:14px"><span class="bps-skeleton bps-skeleton-line lg" style="width:40%"></span><span class="bps-skeleton bps-skeleton-line" style="width:75%"></span></td></tr>'
            + '<tr><td colspan="6" style="padding:14px"><span class="bps-skeleton bps-skeleton-line lg" style="width:35%"></span><span class="bps-skeleton bps-skeleton-line" style="width:60%"></span></td></tr>';
        BPS.rest('/audit?field=' + encodeURIComponent(state.field) + '&source=' + encodeURIComponent(state.source) + '&page=' + state.page + '&per_page=' + state.per_page + '&search=' + encodeURIComponent(state.search))
            .then(function (res) {
                if (mySeq !== loadSeq) return;
                state.total = res.total; state.pages = res.pages;
                if (!res.items.length) {
                    tbody.innerHTML = '<tr><td colspan="6"><div class="bps-empty"><h3>' + escapeHtml(i18n.audit_empty_title || 'No matching entries') + '</h3><p>' + escapeHtml(i18n.audit_empty_body || 'Try a different filter, or come back after the next automation run.') + '</p></div></td></tr>';
                } else {
                    tbody.innerHTML = res.items.map(rowTpl).join('');
                }
                var pg = document.getElementById('bps-audit-pagination');
                if (pg) {
                    var maxPages = Math.max(1, state.pages);
                    var pgLabel = (i18n.audit_pagination_label || i18n.pagination_label || '%total% entries · page %page% of %pages%')
                        .replace('%total%', res.total)
                        .replace('%page%', String(state.page))
                        .replace('%pages%', String(maxPages));
                    pg.innerHTML = '<button type="button" class="bps-btn" id="bps-audit-prev" aria-label="' + escapeHtml(i18n.prev_page || 'Previous page') + '"' + (state.page <= 1 ? ' disabled' : '') + '>&lsaquo;</button> '
                        + '<span>' + escapeHtml(pgLabel) + '</span> '
                        + '<button type="button" class="bps-btn" id="bps-audit-next" aria-label="' + escapeHtml(i18n.next_page || 'Next page') + '"' + (state.page >= maxPages ? ' disabled' : '') + '>&rsaquo;</button>';
                }
                if (table) table.setAttribute('aria-busy', 'false');
            })
            .catch(function (e) {
                if (mySeq !== loadSeq) return;
                if (table) table.setAttribute('aria-busy', 'false');
                tbody.innerHTML = '<tr><td colspan="6"><div class="bps-empty"><h3>' + escapeHtml(i18n.load_failed_title || 'Could not load entries') + '</h3><p>' + escapeHtml(i18n.load_failed_body || 'Check your connection and reload the page.') + '</p></div></td></tr>';
                BPS.toast(e.message || (i18n.load_failed || 'Failed to load'), 'error');
            });
    }

    function clearLog() {
        var body = document.createElement('div');
        body.innerHTML = '<p>' + escapeHtml(i18n.clear_log_body || 'Delete audit entries permanently? AI usage statistics are kept: only the change log is cleared.') + '</p>'
            + '<p><label>' + escapeHtml(i18n.clear_log_scope || 'What to delete') + ' '
            + '<select id="bps-audit-clear-days">'
            + '<option value="90">' + escapeHtml(i18n.clear_90 || 'Entries older than 90 days') + '</option>'
            + '<option value="30">' + escapeHtml(i18n.clear_30 || 'Entries older than 30 days') + '</option>'
            + '<option value="0">' + escapeHtml(i18n.clear_all || 'Everything') + '</option>'
            + '</select></label></p>';
        BPS.modal({
            title: i18n.clear_log_title || 'Clear audit log',
            body: body,
            okLabel: i18n.clear_log || 'Clear log',
            cancelLabel: i18n.cancel || 'Cancel',
            onOk: function (close) {
                var sel = /** @type {HTMLInputElement} */ (document.getElementById('bps-audit-clear-days'));
                var days = sel ? parseInt(sel.value, 10) : 90;
                BPS.rest('/audit/clear', { method: 'POST', data: { days: days } })
                    .then(function (r) {
                        // The server deletes in bounded batches (20s budget) - a huge
                        // table can leave matching rows behind; say so instead of
                        // claiming success and confusing the user when rows remain.
                        var moreLeft = days === 0 && r.remaining > 0;
                        if (moreLeft) {
                            BPS.toast((i18n.cleared_partial || '%d entries deleted: %r remain. Run Clear log again to continue.').replace('%d', String(r.deleted)).replace('%r', String(r.remaining)), 'info', 7000);
                        } else {
                            BPS.toast((i18n.cleared_n || '%d entries deleted.').replace('%d', String(r.deleted)), 'success');
                        }
                        state.page = 1;
                        load();
                    })
                    .catch(BPS.restCatch);
                close(true);
            },
        });
    }

    document.addEventListener('change', function (e) {
        if (/** @type {HTMLElement} */ (e.target).id === 'bps-audit-field') { state.field = /** @type {HTMLInputElement} */ (e.target).value; state.page = 1; load(); }
        if (/** @type {HTMLElement} */ (e.target).id === 'bps-audit-source') { state.source = /** @type {HTMLInputElement} */ (e.target).value; state.page = 1; load(); }
        if (/** @type {HTMLElement} */ (e.target).id === 'bps-audit-per-page') { state.per_page = parseInt(/** @type {HTMLInputElement} */ (e.target).value, 10) || 20; state.page = 1; load(); }
    });

    /**
     * @type {number | null | undefined}
     */
    /** @type {number | undefined} */
    var searchTimer;
    document.addEventListener('input', function (e) {
        if (/** @type {HTMLElement} */ (e.target).id === 'bps-audit-search') {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(function () { state.search = /** @type {HTMLInputElement} */ (e.target).value; state.page = 1; load(); }, 300);
        }
    });

    document.addEventListener('click', function (e) {
        if (/** @type {HTMLElement} */ (e.target).id === 'bps-audit-prev' && state.page > 1) { state.page--; load(); }
        if (/** @type {HTMLElement} */ (e.target).id === 'bps-audit-next' && state.page < state.pages) { state.page++; load(); }
        if (/** @type {HTMLElement} */ (e.target).id === 'bps-audit-clear') clearLog();
    });

    if (document.getElementById('bps-audit-rows')) load();
})();
