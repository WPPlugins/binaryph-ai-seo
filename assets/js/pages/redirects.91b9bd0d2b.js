(function () {
    'use strict';
    if (!window.BPS) return;

    var i18n = (window.bpsCore && window.bpsCore.i18n) || {};

    document.addEventListener('click', function (e) {
        var btn = /** @type {HTMLElement} */ (/** @type {HTMLElement} */ (e.target).closest('.bps-redirect-quick'));
        if (!btn) return;
        var src = /** @type {HTMLInputElement} */ (document.getElementById('bps_red_source'));
        var tgt = /** @type {HTMLInputElement} */ (document.getElementById('bps_red_target'));
        var mt  = /** @type {HTMLInputElement} */ (document.getElementById('bps_red_match_type'));
        var ic  = /** @type {HTMLInputElement} */ (document.getElementById('bps_red_ignore_case'));
        src.value = btn.dataset.source || '';
        // 404 fixes are always exact-match. If the user previously set match_type to
        // 'contains' or similar and didn't reset it, clicking "Redirect to suggestion"
        // would store a contains rule with the 404 URL as a substring - almost certainly
        // not what they intended. Force exact + no ignore_case for the safe default.
        if (mt) {
            mt.value = 'exact';
            mt.dispatchEvent(new Event('change', { bubbles: true })); // refresh placeholder
        }
        if (ic) ic.checked = false;
        // Pre-fill the suggested target when the suggester found a confident match;
        // user can still edit before submitting. Otherwise focus the target field.
        if (btn.dataset.suggested) {
            tgt.value = btn.dataset.suggested;
            tgt.focus();
            tgt.select();
        } else {
            tgt.focus();
        }
        src.scrollIntoView({ block: 'center', behavior: 'smooth' });
    });

    // 404 review-and-redirect: server computes suggestions for every 404 with a
    // confident slug match (≥60% similar_text). Modal lists them all with checkboxes,
    // sorted by confidence; user reviews, ticks the ones to apply, picks 301/302,
    // clicks Apply. Server validates each item again (defensive) and creates only
    // the checked rows. Every redirect is an explicit user decision.
    //
    // 404 noise cleanup: deletes existing log rows whose URL matches a bot-scan
    // pattern. Never creates redirects - pure cleanup.
    var statusEl = document.getElementById('bps-404-bulk-status');
    /**
     * @param {string | null} msg
     */
    function setStatus(msg) { if (statusEl) statusEl.textContent = msg; }
    /**
     * @param {string} s
     */
    function escHtml(s) {
        return String(s).replace(/[&<>"']/g, function (/** @type {string} */ c) {
            return /** @type {Record<string, string>} */ ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
        });
    }
    /**
     * @param {number} score
     */
    function confidenceClass(score) {
        if (score >= 85) return 'bps-conf-high';
        if (score >= 75) return 'bps-conf-mid';
        return 'bps-conf-low';
    }

    // ---------- Review redirects modal ----------
    var reviewBtn = /** @type {HTMLInputElement} */ (document.getElementById('bps-404-review'));
    if (reviewBtn) reviewBtn.addEventListener('click', function () {
        reviewBtn.disabled = true;
        setStatus(i18n.computing_suggestions || 'Computing suggestions…');
        BPS.rest('/redirects/preview-suggestions').then(function (res) {
            setStatus('');
            reviewBtn.disabled = false;
            res = res || {};
            var sugs = res.suggestions || [];
            var meta = {
                scanned: parseInt(res.scanned || 0, 10),
                total: parseInt(res.total_unresolved || 0, 10),
                cap: parseInt(res.cap || 0, 10),
            };
            if (!sugs.length) {
                if (meta.total === 0) {
                    BPS.toast(i18n.no_unresolved_404s || 'No unresolved 404s.', 'info', 4000);
                } else if (meta.scanned < meta.total) {
                    BPS.toast('Scanned the top ' + meta.scanned + ' of ' + meta.total + ' 404s: none had a confident slug match. Use the per-row buttons for manual review.', 'info', 7000);
                } else {
                    BPS.toast('No high-confidence suggestions found across all ' + meta.total + ' unresolved 404s. Use the per-row buttons for manual review.', 'info', 7000);
                }
                return;
            }
            openReviewModal(sugs, meta);
        }).catch(function (err) {
            setStatus('');
            reviewBtn.disabled = false;
            BPS.toast((err && err.message) || (i18n.suggestions_failed || 'Could not compute suggestions'), 'error');
        });
    });

    /**
     * @param {any[]} suggestions
     * @param {{ scanned: any; total: any; cap?: number; }} meta
     */
    function openReviewModal(suggestions, meta) {
        // Build modal body. Compact layout: sticky controls header + scrollable
        // checkbox list + footer with running count and apply button.
        var bodyEl = document.createElement('div');
        bodyEl.className = 'bps-review-modal';

        // Single source-of-truth row renderer so the initial render and the
        // sort-toggle re-render produce identical markup. Avoids drift between
        // the two when columns get added/changed.
        /**
         * @param {{ url: string, target: string, similarity: number, hits: number, type: string, type_label: string }} s
         * @param {number} i
         * @param {boolean} isChecked
         */
        function renderRow(s, i, isChecked) {
            var conf = confidenceClass(s.similarity);
            var icon = s.similarity >= 85 ? '✓' : (s.similarity >= 75 ? '·' : '⚠');
            var typeLabel = s.type_label || '';
            var typeKey = s.type || '';
            return ''
                + '<label class="bps-review-row" data-i="' + i + '">'
                +   '<input type="checkbox" class="bps-review-cb"' + (isChecked ? ' checked' : '') + ' data-i="' + i + '">'
                +   '<span class="bps-pill bps-pill-type bps-review-type" data-type="' + escHtml(typeKey) + '">' + escHtml(typeLabel) + '</span>'
                +   '<span class="bps-review-source" title="' + escHtml(s.url) + '">' + escHtml(s.url) + '</span>'
                +   '<span class="bps-review-arrow" aria-hidden="true">→</span>'
                +   '<span class="bps-review-target" title="' + escHtml(s.target) + '">' + escHtml(s.target) + '</span>'
                +   '<span class="bps-review-conf ' + conf + '">' + icon + ' ' + s.similarity + '%</span>'
                +   (s.hits > 1 ? '<span class="bps-review-hits">' + s.hits + '×</span>' : '<span class="bps-review-hits"></span>')
                + '</label>';
        }

        var rows = suggestions.map(function (/** @type {{ url: string, target: string, similarity: number, hits: number, type: string, type_label: string }} */ s, /** @type {number} */ i) {
            return renderRow(s, i, s.similarity >= 75);
        }).join('');

        var preCheckedCount = suggestions.filter(function (/** @type {{ url: string, target: string, similarity: number, hits: number, type: string, type_label: string }} */ s) { return s.similarity >= 75; }).length;

        // Coverage banner: when the cap was hit AND there are more unresolved
        // 404s than we scanned, tell the user explicitly. Otherwise stay quiet.
        var coverageBanner = '';
        if (meta && meta.scanned < meta.total) {
            var noSugs = meta.scanned - suggestions.length;
            coverageBanner = '<div class="bps-review-coverage">'
                + '<strong>Showing ' + suggestions.length + ' suggestions</strong> from the top '
                + meta.scanned + ' (of ' + meta.total + ' unresolved 404s, sorted by hits). '
                + (noSugs > 0 ? noSugs + ' scanned URLs had no confident slug match. ' : '')
                + 'After applying, run <em>Review redirects</em> again to scan the next ' + (meta.total - meta.scanned) + '.'
                + '</div>';
        } else if (meta && suggestions.length < meta.total) {
            coverageBanner = '<div class="bps-review-coverage">'
                + '<strong>' + suggestions.length + ' suggestions</strong> across all ' + meta.total + ' unresolved 404s. '
                + 'The remaining ' + (meta.total - suggestions.length) + ' had no confident slug match: use the per-row buttons for manual review.'
                + '</div>';
        }

        bodyEl.innerHTML = ''
            + coverageBanner
            + '<div class="bps-review-controls">'
            +   '<label class="bps-review-selectall"><input type="checkbox" id="bps-review-selectall"> ' + escHtml(i18n.select_all || 'Select all') + '</label>'
            +   '<div class="bps-review-sort">'
            +     '<span class="bps-card-meta">' + escHtml(i18n.sort_label || 'Sort:') + '</span>'
            +     '<label><input type="radio" name="bps-review-sort" value="confidence" checked> ' + escHtml(i18n.sort_confidence || 'Confidence') + '</label>'
            +     '<label><input type="radio" name="bps-review-sort" value="hits"> ' + escHtml(i18n.sort_hits || 'Hits') + '</label>'
            +   '</div>'
            +   '<div class="bps-review-code">'
            +     '<span class="bps-card-meta" title="301 = permanent (cached by browsers ~1 year). 302 = temporary (re-checked daily, easy to roll back if a redirect turns out wrong).">' + escHtml(i18n.type_label || 'Type:') + '</span>'
            +     '<label><input type="radio" name="bps-review-code" value="301" checked> ' + escHtml(i18n.code_301 || '301 permanent') + '</label>'
            +     '<label><input type="radio" name="bps-review-code" value="302"> ' + escHtml(i18n.code_302 || '302 temporary') + '</label>'
            +   '</div>'
            + '</div>'
            + '<div class="bps-review-legend">'
            +   '<span class="bps-card-meta">' + escHtml(i18n.review_legend || '≥85% pre-checked  ·  60-74% needs review (unchecked)  ·  ⚠ low confidence') + '</span>'
            + '</div>'
            + '<div class="bps-review-list" id="bps-review-list">' + rows + '</div>'
            + '<div class="bps-review-footer">'
            +   '<span id="bps-review-count" class="bps-card-meta">' + preCheckedCount + ' of ' + suggestions.length + ' selected</span>'
            + '</div>';

        var modalRef = BPS.modal({
            title: 'Review ' + suggestions.length + ' suggested redirects',
            body: bodyEl,
            okLabel: 'Apply ' + preCheckedCount + ' redirects',
            cancelLabel: i18n.cancel || 'Cancel',
            onOk: function (close) {
                var code = parseInt(/** @type {HTMLInputElement} */ (bodyEl.querySelector('input[name="bps-review-code"]:checked')).value, 10);
                if (![301, 302].includes(code)) code = 301;
                /**
                 * @type {{ source: any; target: any; }[]}
                 */
                var picked = [];
                bodyEl.querySelectorAll('.bps-review-cb:checked').forEach(function (cb) {
                    var s = suggestions[parseInt(/** @type {string} */ (/** @type {HTMLElement} */ (cb).dataset.i), 10)];
                    if (s) picked.push({ source: s.url, target: s.target });
                });
                if (picked.length === 0) {
                    BPS.toast(i18n.nothing_selected || 'Nothing selected: pick at least one row or click Cancel.', 'info');
                    return;
                }
                close(true);
                applySelection(picked, code);
            },
        });

        // Wire interactions.
        var listEl = /** @type {HTMLElement} */ (bodyEl.querySelector('#bps-review-list'));
        var countEl = /** @type {HTMLElement} */ (bodyEl.querySelector('#bps-review-count'));
        var selectAllCb = /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-review-selectall'));
        var okBtn = modalRef.el.querySelector('.bps-modal-ok');

        function refreshCount() {
            var checked = bodyEl.querySelectorAll('.bps-review-cb:checked').length;
            var total = suggestions.length;
            countEl.textContent = checked + ' of ' + total + ' selected';
            if (okBtn) okBtn.textContent = checked === 0 ? (i18n.apply || 'Apply') : ('Apply ' + checked + ' redirect' + (checked === 1 ? '' : 's'));
            if (selectAllCb) {
                selectAllCb.checked = checked === total && total > 0;
                selectAllCb.indeterminate = checked > 0 && checked < total;
            }
        }

        listEl.addEventListener('change', function (e) {
            if (/** @type {HTMLElement} */ (e.target).classList.contains('bps-review-cb')) refreshCount();
        });

        if (selectAllCb) selectAllCb.addEventListener('change', function () {
            var on = selectAllCb.checked;
            bodyEl.querySelectorAll('.bps-review-cb').forEach(function (cb) { /** @type {HTMLInputElement} */ (cb).checked = on; });
            refreshCount();
        });

        bodyEl.querySelectorAll('input[name="bps-review-sort"]').forEach(function (radio) {
            radio.addEventListener('change', function () {
                var by = /** @type {HTMLInputElement} */ (radio).value;
                // Capture currently-checked indices BEFORE re-rendering so we
                // can restore checks after the rows shuffle.
                /** @type {Record<number, boolean>} */
                var checkedIdx = {};
                bodyEl.querySelectorAll('.bps-review-cb:checked').forEach(function (cb) {
                    checkedIdx[parseInt(/** @type {string} */ (/** @type {HTMLElement} */ (cb).dataset.i), 10)] = true;
                });
                var ordered = suggestions.map(function (/** @type {any} */ s, /** @type {any} */ i) { return { s: s, i: i }; });
                ordered.sort(function (/** @type {{ s: { url: string, target: string, similarity: number, hits: number, type: string, type_label: string }, i: number }} */ a, /** @type {{ s: { url: string, target: string, similarity: number, hits: number, type: string, type_label: string }, i: number }} */ b) {
                    if (by === 'hits') {
                        if (a.s.hits !== b.s.hits) return b.s.hits - a.s.hits;
                        return b.s.similarity - a.s.similarity;
                    }
                    if (a.s.similarity !== b.s.similarity) return b.s.similarity - a.s.similarity;
                    return b.s.hits - a.s.hits;
                });
                listEl.innerHTML = ordered.map(function (/** @type {{ s: { url: string, target: string, similarity: number, hits: number, type: string, type_label: string }, i: number }} */ item) {
                    return renderRow(item.s, item.i, !!checkedIdx[item.i]);
                }).join('');
            });
        });

        refreshCount();
    }

    /**
     * @param {any[]} items
     * @param {string | number} code
     */
    function applySelection(items, code) {
        setStatus('Applying ' + items.length + ' redirects…');
        BPS.rest('/redirects/apply-selected', { method: 'POST', data: { items: items, code: code } })
            .then(function (res) {
                var created = (res && res.created) || 0;
                var skipped = (res && res.skipped) || 0;
                var msg = 'Created ' + created + ' redirect' + (created === 1 ? '' : 's') + ' (' + code + ')';
                if (skipped > 0) msg += ', ' + skipped + ' skipped (already redirected or self-loop)';
                BPS.toast(msg, 'success', 6000);
                setTimeout(function () { window.location.reload(); }, 1500);
            })
            .catch(function (err) {
                setStatus('');
                BPS.toast((err && err.message) || (i18n.apply_failed || 'Apply failed'), 'error');
            });
    }

    // ---------- Noise cleanup ----------
    var noiseBtn = /** @type {HTMLInputElement} */ (document.getElementById('bps-404-clean-noise'));
    if (noiseBtn) noiseBtn.addEventListener('click', function () {
        BPS.modal({
            title: i18n.clean_noise_title || 'Clear bot-scan noise from the 404 log?',
            body: '<p>' + escHtml(i18n.clean_noise_body || 'This deletes 404 entries whose URL matches a known attack / scanner pattern (/.env, /wp-config.bak, /xmlrpc.php, etc.). Real 404s from missing pages are not touched.') + '</p>',
            okLabel: i18n.clean_noise_ok || 'Clear noise',
            cancelLabel: i18n.cancel || 'Cancel',
            onOk: function (close) {
                close(true);
                noiseBtn.disabled = true;
                setStatus(i18n.scanning || 'Scanning…');
                BPS.rest('/redirects/clean-noise', { method: 'POST' })
                    .then(function (res) {
                        BPS.toast('Removed ' + (res.deleted || 0) + ' noise entries from ' + (res.scanned || 0) + ' scanned.', 'success', 5000);
                        setTimeout(function () { window.location.reload(); }, 1200);
                    })
                    .catch(function (err) {
                        BPS.toast((err && err.message) || (i18n.cleanup_failed || 'Cleanup failed'), 'error');
                        noiseBtn.disabled = false;
                    });
            },
        });
    });

    // ---------- Add-form: 410/451 hide target requirement ----------
    // Maintenance codes don't need a destination URL. Toggle the `required`
    // attribute and the visual hint so the form's HTML5 validation matches.
    var codeSel = /** @type {HTMLInputElement} */ (document.getElementById('bps_red_code'));
    var tgtInput = /** @type {HTMLInputElement} */ (document.getElementById('bps_red_target'));
    var tgtHint = document.getElementById('bps_red_target_hint');
    function syncTargetRequired() {
        if (!codeSel || !tgtInput) return;
        var c = parseInt(codeSel.value, 10);
        var maintenance = (c === 410 || c === 451);
        tgtInput.required = !maintenance;
        tgtInput.disabled = maintenance;
        if (tgtHint) tgtHint.style.display = maintenance ? 'block' : 'none';
    }
    if (codeSel) {
        codeSel.addEventListener('change', syncTargetRequired);
        syncTargetRequired();
    }

    // ---------- Add-form: dynamic source placeholder ----------
    // The same input means different things per match type. A static placeholder
    // pegged to "exact" misleads users on Contains / Starts / Ends / Regex. Update
    // the placeholder live so users see the right hint inline.
    var matchSel = /** @type {HTMLInputElement} */ (document.getElementById('bps_red_match_type'));
    var srcInput = /** @type {HTMLInputElement} */ (document.getElementById('bps_red_source'));
    /** @type {Record<string, string>} */
    var placeholders = {
        exact:    '/old-page/',
        contains: 'oranges',
        starts:   '/category/old/',
        ends:     '.html',
        regex:    '^/blog/(.+)$'
    };
    function syncSourcePlaceholder() {
        if (!matchSel || !srcInput) return;
        srcInput.placeholder = placeholders[matchSel.value] || '/old-page/';
    }
    if (matchSel) {
        matchSel.addEventListener('change', syncSourcePlaceholder);
        syncSourcePlaceholder();
    }

    // ---------- Active redirects: search, bulk actions, edit modal, toggle, export ----------
    var tableBody = document.querySelector('.bps-redirects-table tbody');
    var searchInput = /** @type {HTMLInputElement} */ (document.getElementById('bps-redirects-search'));
    var countLabel = document.getElementById('bps-redirects-count');
    var bulkSel = /** @type {HTMLInputElement} */ (document.getElementById('bps-redirects-bulk-action'));
    var bulkApply = /** @type {HTMLInputElement} */ (document.getElementById('bps-redirects-bulk-apply'));
    var selectAll = /** @type {HTMLInputElement} */ (document.getElementById('bps-redirects-selectall'));
    var selectedLabel = document.getElementById('bps-redirects-selected');
    var exportBtn = document.getElementById('bps-redirects-export');

    function getRows() { return tableBody ? Array.prototype.slice.call(tableBody.querySelectorAll('tr.bps-redirect-row')) : []; }

    function refreshSelected() {
        var rows = getRows();
        var checked = rows.filter(function (r) {
            var cb = r.querySelector('.bps-redirect-cb');
            return cb && cb.checked && r.style.display !== 'none';
        });
        if (selectedLabel) selectedLabel.textContent = checked.length + ' ' + (i18n.selected || 'selected');
        if (bulkApply) bulkApply.disabled = !(checked.length > 0 && bulkSel && bulkSel.value);
        if (selectAll) {
            var visible = rows.filter(function (r) { return r.style.display !== 'none'; });
            selectAll.checked = visible.length > 0 && checked.length === visible.length;
            selectAll.indeterminate = checked.length > 0 && checked.length < visible.length;
        }
    }

    // Client-side search filter - instant, no REST round-trip. Hides rows whose
    // pre-rendered `data-haystack` (lowercased "source target match_type") doesn't
    // include the search term. Selected-but-hidden rows stay checked so the count
    // doesn't lie, but they're excluded from bulk actions.
    if (searchInput) {
        searchInput.addEventListener('input', function () {
            var q = (searchInput.value || '').trim().toLowerCase();
            var rows = getRows();
            var visible = 0;
            rows.forEach(function (r) {
                var hay = r.dataset.haystack || '';
                var match = !q || hay.indexOf(q) !== -1;
                r.style.display = match ? '' : 'none';
                if (match) visible++;
            });
            if (countLabel) countLabel.textContent = q
                ? (visible === 1 ? (i18n.match_one || '1 match') : (i18n.matches_count || '%d matches').replace('%d', String(visible)))
                : ((i18n.redirects_count || '%d redirects').replace('%d', String(rows.length)));
            refreshSelected();
        });
    }

    if (selectAll) {
        selectAll.addEventListener('change', function () {
            var on = selectAll.checked;
            getRows().forEach(function (r) {
                if (r.style.display === 'none') return;
                var cb = r.querySelector('.bps-redirect-cb');
                if (cb) cb.checked = on;
            });
            refreshSelected();
        });
    }

    if (tableBody) {
        tableBody.addEventListener('change', function (e) {
            if (/** @type {HTMLElement} */ (e.target).classList.contains('bps-redirect-cb')) refreshSelected();
        });
    }
    if (bulkSel) bulkSel.addEventListener('change', refreshSelected);

    // Bulk apply: collect checked-and-visible row ids, confirm destructive actions,
    // hit /redirects/bulk-action, reload on success. We avoid optimistic DOM removal
    // because the row markup carries a lot of derived state (status switch, schedule
    // text, etc.) - easier to just reload than reconstruct.
    if (bulkApply) {
        bulkApply.addEventListener('click', function () {
            var action = bulkSel && bulkSel.value;
            if (!action) return;
            var ids = getRows().filter(function (r) {
                if (r.style.display === 'none') return false;
                var cb = r.querySelector('.bps-redirect-cb');
                return cb && cb.checked;
            }).map(function (r) { return parseInt(/** @type {string} */ (r.dataset.id), 10); }).filter(Boolean);
            if (!ids.length) return;
            var doIt = function () {
                bulkApply.disabled = true;
                BPS.rest('/redirects/bulk-action', { method: 'POST', data: { action: action, ids: ids } })
                    .then(function (res) {
                        BPS.toast(action + ': ' + (res.count || 0) + ' redirect(s)', 'success', 4000);
                        setTimeout(function () { window.location.reload(); }, 800);
                    })
                    .catch(function (err) {
                        bulkApply.disabled = false;
                        BPS.toast((err && err.message) || (i18n.bulk_failed || 'Bulk action failed'), 'error');
                    });
            };
            if (action === 'delete') {
                BPS.modal({
                    title: 'Delete ' + ids.length + ' redirect(s)?',
                    body: '<p>' + escHtml(i18n.delete_redirects_body || 'This cannot be undone. Visitors hitting these source URLs will get a 404 again.') + '</p>',
                    okLabel: i18n.delete_label || 'Delete',
                    cancelLabel: i18n.cancel || 'Cancel',
                    onOk: function (close) { close(true); doIt(); },
                });
            } else {
                doIt();
            }
        });
    }

    // Per-row Active switch - single-click toggle, persists immediately.
    if (tableBody) {
        tableBody.addEventListener('change', function (e) {
            if (!/** @type {HTMLElement} */ (e.target).classList.contains('bps-redirect-active-toggle')) return;
            var input = /** @type {HTMLInputElement} */ (e.target);
            var id = parseInt(/** @type {string} */ (input.dataset.id), 10);
            if (!id) return;
            var newActive = input.checked ? 1 : 0;
            input.disabled = true;
            BPS.rest('/redirects/update', { method: 'POST', data: { id: id, data: { active: newActive } } })
                .then(function () {
                    input.disabled = false;
                    var row = /** @type {HTMLElement} */ (input.closest('tr.bps-redirect-row'));
                    // Update row's data-active so next bulk filter sees fresh state,
                    // and refresh the switch tooltip - it was server-rendered with
                    // the old state and would stay stale forever otherwise.
                    if (row) row.dataset.active = String(newActive);
                    var lab = /** @type {HTMLElement} */ (input.closest('.bps-switch'));
                    if (lab) {
                        lab.title = newActive
                            ? (i18n.active_click_pause || 'Active: click to pause')
                            : (i18n.paused_click_activate || 'Paused: click to activate');
                    }
                    BPS.toast(newActive ? (i18n.activated || 'Activated') : (i18n.deactivated || 'Deactivated'), 'success', 2500);
                })
                .catch(function (err) {
                    input.checked = !newActive;
                    input.disabled = false;
                    BPS.toast((err && err.message) || (i18n.update_failed || 'Could not update'), 'error');
                });
        });
    }

    // Edit modal - pre-fills from row dataset so we don't need an extra REST call.
    // The match-type select drives whether ignore_case is meaningful; for now we
    // expose all fields and let the user see what they're editing.
    /**
     * @param {HTMLElement} row
     */
    function openEditModal(row) {
        var bodyEl = document.createElement('div');
        bodyEl.className = 'bps-edit-modal';
        bodyEl.innerHTML = ''
            + '<div class="bps-form-row">'
            +   '<label>' + escHtml(i18n.source_label || 'Source') + '</label>'
            +   '<input type="text" id="bps-edit-source" class="bps-input" value="">'
            + '</div>'
            + '<div class="bps-form-row bps-form-row-split">'
            +   '<div>'
            +     '<label>' + escHtml(i18n.match_type_label || 'Match type') + '</label>'
            +     '<select id="bps-edit-match-type" class="bps-input">'
            +       '<option value="exact">' + escHtml(i18n.match_exact || 'Exact') + '</option>'
            +       '<option value="contains">' + escHtml(i18n.match_contains || 'Contains') + '</option>'
            +       '<option value="starts">' + escHtml(i18n.match_starts || 'Starts with') + '</option>'
            +       '<option value="ends">' + escHtml(i18n.match_ends || 'Ends with') + '</option>'
            +       '<option value="regex">' + escHtml(i18n.match_regex || 'Regex') + '</option>'
            +     '</select>'
            +   '</div>'
            +   '<div>'
            +     '<label class="bps-checkbox-row"><input type="checkbox" id="bps-edit-ignore-case"> ' + escHtml(i18n.ignore_case || 'Ignore case') + '</label>'
            +   '</div>'
            + '</div>'
            + '<div class="bps-form-row">'
            +   '<label>' + escHtml(i18n.target_label || 'Target') + '</label>'
            +   '<input type="text" id="bps-edit-target" class="bps-input" value="">'
            + '</div>'
            + '<div class="bps-form-row bps-form-row-split">'
            +   '<div>'
            +     '<label>' + escHtml(i18n.code_label || 'Code') + '</label>'
            +     '<select id="bps-edit-code" class="bps-input">'
            +       '<option value="301">301: permanent</option>'
            +       '<option value="302">302: temporary</option>'
            +       '<option value="307">307: temporary (preserves method)</option>'
            +       '<option value="410">410: content deleted</option>'
            +       '<option value="451">451: unavailable for legal reasons</option>'
            +     '</select>'
            +   '</div>'
            +   '<div>'
            +     '<label class="bps-checkbox-row"><input type="checkbox" id="bps-edit-active"> ' + escHtml(i18n.active_label || 'Active') + '</label>'
            +   '</div>'
            + '</div>'
            + '<div class="bps-form-row bps-form-row-split">'
            +   '<div><label>' + escHtml(i18n.activate_at || 'Activate at') + '</label><input type="datetime-local" id="bps-edit-activate-at" class="bps-input"></div>'
            +   '<div><label>' + escHtml(i18n.deactivate_at || 'Deactivate at') + '</label><input type="datetime-local" id="bps-edit-deactivate-at" class="bps-input"></div>'
            + '</div>';

        // Convert UTC mysql datetime back to a datetime-local-friendly string in
        // site time so the input shows what the user expects.
        /**
         * @param {string | undefined} utcStr
         */
        function utcToLocalInput(utcStr) {
            if (!utcStr) return '';
            // The server already passed it through mysql2date in a wider format for
            // the schedule-meta line, but the data attribute is raw UTC. We treat
            // it as UTC and shift to the local timezone for display.
            var safe = utcStr.replace(' ', 'T') + 'Z';
            var d = new Date(safe);
            if (isNaN(d.getTime())) return '';
            var pad = function (/** @type {number} */ n) { return n < 10 ? '0' + n : '' + n; };
            return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate())
                + 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes());
        }
        /**
         * @param {string | number | Date} local
         */
        function localInputToUtcMysql(local) {
            if (!local) return null;
            var d = new Date(local);
            if (isNaN(d.getTime())) return null;
            var pad = function (/** @type {number} */ n) { return n < 10 ? '0' + n : '' + n; };
            return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate())
                + ' ' + pad(d.getUTCHours()) + ':' + pad(d.getUTCMinutes()) + ':' + pad(d.getUTCSeconds());
        }

        /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-source')).value = row.dataset.source || '';
        /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-target')).value = row.dataset.target || '';
        /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-match-type')).value = row.dataset.matchType || 'exact';
        /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-ignore-case')).checked = row.dataset.ignoreCase === '1';
        /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-active')).checked = row.dataset.active === '1';
        /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-code')).value = row.dataset.code || '301';
        /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-activate-at')).value = utcToLocalInput(row.dataset.activateAt);
        /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-deactivate-at')).value = utcToLocalInput(row.dataset.deactivateAt);

        BPS.modal({
            title: i18n.edit_redirect || 'Edit redirect',
            body: bodyEl,
            okLabel: i18n.save_changes || 'Save changes',
            cancelLabel: i18n.cancel || 'Cancel',
            onOk: function (close) {
                var data = {
                    source: /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-source')).value,
                    target: /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-target')).value,
                    match_type: /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-match-type')).value,
                    ignore_case: /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-ignore-case')).checked ? 1 : 0,
                    active: /** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-active')).checked ? 1 : 0,
                    code: parseInt(/** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-code')).value, 10),
                    activate_at: localInputToUtcMysql(/** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-activate-at')).value),
                    deactivate_at: localInputToUtcMysql(/** @type {HTMLInputElement} */ (bodyEl.querySelector('#bps-edit-deactivate-at')).value),
                };
                var id = parseInt(/** @type {string} */ (row.dataset.id), 10);
                BPS.rest('/redirects/update', { method: 'POST', data: { id: id, data: data } })
                    .then(function () {
                        close(true);
                        BPS.toast(i18n.redirect_updated || 'Redirect updated', 'success', 3000);
                        setTimeout(function () { window.location.reload(); }, 800);
                    })
                    .catch(function (err) {
                        BPS.toast((err && err.message) || (i18n.save_failed || 'Could not save'), 'error');
                    });
            },
        });
    }

    if (tableBody) {
        tableBody.addEventListener('click', function (e) {
            var btn = /** @type {HTMLElement} */ (e.target).closest('.bps-redirect-edit');
            if (!btn) return;
            var row = btn.closest('tr.bps-redirect-row');
            if (row) openEditModal(/** @type {HTMLElement} */ (row));
        });
    }

    // CSV export - direct navigation to the GET endpoint with the WP-Nonce param.
    // wp_rest expects either an X-WP-Nonce header or the `_wpnonce` query arg; the
    // latter is what works for a direct download click.
    if (exportBtn) {
        exportBtn.addEventListener('click', function () {
            var url = (window.bpsCore && window.bpsCore.rest_url ? window.bpsCore.rest_url : '/wp-json/bps/v1/')
                + 'redirects/export-csv?_wpnonce=' + encodeURIComponent(/** @type {string} */ (/** @type {BpsCoreData} */ (window.bpsCore).nonce));
            window.location.href = url;
        });
    }
})();
