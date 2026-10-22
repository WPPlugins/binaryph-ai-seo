(function () {
    'use strict';
    if (!window.BPS) return;

    var i18n = (window.bpsCore && window.bpsCore.i18n) || {};

    /**
     * @param {string | null} s
     */
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (/** @type {string} */ c) {
            return /** @type {Record<string, string>} */ ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
        });
    }

    /**
     * @param {{ posts_with_kw: any; posts_with_desc: any; posts_with_title: any; posts_with_canonical: any; posts_with_noindex: any; posts_with_primary_cat: number; term_meta_present: number; redirects: string; unsupported_redirects: string; logs_404: string | number; schema_customizations: { [x: string]: string; }; }} s
     */
    function summaryHtml(s) {
        var lines = [];
        lines.push('<li>' + (i18n.scan_seo_fields || 'SEO fields:') + ' <strong>' + (s.posts_with_kw || 0) + '</strong> ' + (i18n.scan_keyword || 'keyword') + ' · <strong>' + (s.posts_with_desc || 0) + '</strong> ' + (i18n.scan_snippet || 'snippet') + ' · <strong>' + (s.posts_with_title || 0) + '</strong> ' + (i18n.scan_title || 'title') + ' · <strong>' + (s.posts_with_canonical || 0) + '</strong> ' + (i18n.scan_canonical || 'canonical') + '</li>');
        lines.push('<li>' + (i18n.scan_noindex_flags || 'Hide-from-Google flags:') + ' <strong>' + (s.posts_with_noindex || 0) + '</strong></li>');
        if (s.posts_with_primary_cat > 0) {
            lines.push('<li>' + (i18n.scan_primary_categories || 'Primary categories:') + ' <strong>' + s.posts_with_primary_cat + '</strong></li>');
        }
        if (s.term_meta_present > 0) {
            lines.push('<li>' + (i18n.scan_term_meta || 'Term-level SEO entries:') + ' <strong>' + s.term_meta_present + '</strong></li>');
        }
        if (typeof s.redirects === 'number') {
            lines.push('<li>' + (i18n.scan_redirects || 'Redirects:') + ' <strong>' + s.redirects + '</strong>' + (s.unsupported_redirects ? ' <span class="bps-card-meta">(' + s.unsupported_redirects + ' ' + (i18n.scan_unsupported_redirects || 'non-exact patterns will be skipped') + ')</span>' : '') + '</li>');
        }
        if (typeof s.logs_404 === 'number' && s.logs_404 > 0) {
            lines.push('<li>' + (i18n.scan_404_logs || '404 log entries:') + ' <strong>' + s.logs_404 + '</strong></li>');
        }
        if (s.schema_customizations && typeof s.schema_customizations === 'object') {
            var schemaTypes = Object.keys(s.schema_customizations);
            if (schemaTypes.length > 0) {
                var parts = schemaTypes.map(function (t) { return esc(t) + ' ×' + s.schema_customizations[t]; });
                lines.push('<li style="color:var(--bps-warn,#a16207)"><strong>' + (i18n.scan_schema_headsup || 'Heads-up, not migrated:') + '</strong> ' + parts.join(', ') + '. <span class="bps-card-meta">' + (i18n.scan_schema_note || 'These per-post schema customizations stay in the source plugin\'s data; you will need to re-enter them in the BinaryPH metabox after switching to Standalone, or leave the source plugin active in Defer mode.') + '</span></li>');
            }
        }
        return '<ul style="margin:8px 0 0;padding-left:20px;font-size:12px">' + lines.join('') + '</ul>';
    }

    /**
     * @param {{ meta_copied: any; noindex_copied: any; term_meta_copied: number; redirects_copied: any; redirects_skipped: string; logs_404_copied: any; errors: any[]; }} r
     */
    function runResultHtml(r) {
        var lines = [];
        lines.push('<li>' + (i18n.run_meta_copied || 'SEO fields copied:') + ' <strong>' + (r.meta_copied || 0) + '</strong></li>');
        lines.push('<li>' + (i18n.run_noindex_copied || 'Hide-from-Google flags copied:') + ' <strong>' + (r.noindex_copied || 0) + '</strong></li>');
        if (r.term_meta_copied > 0) {
            lines.push('<li>' + (i18n.run_term_meta_copied || 'Term-level SEO entries copied:') + ' <strong>' + r.term_meta_copied + '</strong></li>');
        }
        lines.push('<li>' + (i18n.run_redirects_copied || 'Redirects copied:') + ' <strong>' + (r.redirects_copied || 0) + '</strong>' + (r.redirects_skipped ? ' <span class="bps-card-meta">(' + r.redirects_skipped + ' ' + (i18n.run_redirects_skipped || 'skipped') + ')</span>' : '') + '</li>');
        lines.push('<li>' + (i18n.run_logs_copied || '404 log entries copied:') + ' <strong>' + (r.logs_404_copied || 0) + '</strong></li>');
        if (r.errors && r.errors.length) {
            lines.push('<li style="color:var(--bps-error)">' + (i18n.run_errors || 'Errors:') + ' ' + esc(r.errors.join(', ')) + '</li>');
        }
        return '<ul style="margin:8px 0 0;padding-left:20px">' + lines.join('') + '</ul>';
    }

    document.addEventListener('click', function (e) {
        var preview = /** @type {HTMLElement} */ (e.target).closest('.bps-import-preview');
        var run = /** @type {HTMLElement} */ (e.target).closest('.bps-import-run');
        if (!preview && !run) return;

        var btn = /** @type {HTMLInputElement} */ (preview || run);
        var source = /** @type {string} */ (btn.dataset.source);
        var card = btn.closest('.bps-import-card');
        var scanHost = card ? card.querySelector('.bps-import-scan') : null;

        if (preview) {
            btn.disabled = true; btn.setAttribute('aria-busy', 'true');
            BPS.rest('/migrate/scan', { method: 'POST', data: { source: source } }).then(function (s) {
                if (scanHost) scanHost.innerHTML = summaryHtml(s);
                BPS.toast(i18n.preview_ready || 'Preview ready', 'info');
            }).catch(function (err) {
                BPS.toast(err.message || (i18n.scan_failed || 'Scan failed'), 'error');
            }).then(function () {
                btn.disabled = false; btn.removeAttribute('aria-busy');
            });
        }

        if (run) {
            BPS.modal({
                title: (i18n.import_confirm_title || 'Import from') + ' ' + source.charAt(0).toUpperCase() + source.slice(1) + '?',
                body: '<p>' + (i18n.import_confirm_body || 'This will copy SEO fields, redirects, and 404 logs into BinaryPH AI SEO. Your original plugin\'s data is left untouched. Existing BinaryPH AI SEO values for the same posts <strong>will be overwritten</strong>. Continue?') + '</p>',
                okLabel: i18n.import_confirm_ok || 'Run import',
                cancelLabel: i18n.cancel || 'Cancel',
                onOk: function (close) {
                    close(true);
                    btn.disabled = true; btn.setAttribute('aria-busy', 'true');

                    var importState = { cancelled: false, finished: false };
                    /**
                     * @param {string | null} html
                     * @param {string} message
                     * @param {string} type
                     */
                    function finalize(html, message, type) {
                        if (importState.finished) return;
                        importState.finished = true;
                        if (scanHost && html != null) scanHost.innerHTML = html;
                        if (message) BPS.toast(message, type || 'info');
                        btn.disabled = false; btn.removeAttribute('aria-busy');
                    }

                    if (scanHost) {
                        scanHost.innerHTML = ''
                            + '<div class="bps-progress" role="progressbar" aria-label="' + esc(i18n.importing_label || 'Importing') + '"><div class="bps-progress-bar"></div></div>'
                            + '<div style="display:flex;align-items:center;gap:10px;margin-top:8px;flex-wrap:wrap">'
                            +   '<span class="bps-card-meta">' + esc(i18n.importing || 'Importing…') + '</span>'
                            +   '<span class="bps-spacer" style="flex:1"></span>'
                            +   '<button type="button" class="bps-btn bps-btn-danger bps-import-stop">' + esc(i18n.stop || 'Stop') + '</button>'
                            + '</div>';
                        var stopBtn = /** @type {HTMLInputElement} */ (scanHost.querySelector('.bps-import-stop'));
                        if (stopBtn) stopBtn.addEventListener('click', function () {
                            if (importState.cancelled || importState.finished) return;
                            importState.cancelled = true;
                            stopBtn.disabled = true;
                            stopBtn.textContent = i18n.stopping || 'Stopping…';
                            // Tell the server to abort at the next checkpoint.
                            BPS.rest('/migrate/cancel', { method: 'POST' }).catch(function () {});
                            // Surface stopped state immediately - the in-flight /migrate/run
                            // will eventually return; its result is then ignored.
                            finalize(
                                '<div class="bps-card-meta">Stopped. Partial data may have been imported. Re-run later to finish.</div>',
                                'Import stopped',
                                'info'
                            );
                        });
                    }

                    BPS.rest('/migrate/run', { method: 'POST', data: { source: source, dry_run: false } }).then(function (r) {
                        if (importState.finished) return; // user cancelled, ignore late result
                        if (r && r.cancelled) {
                            finalize(runResultHtml(r), 'Import stopped: partial data imported', 'info');
                        } else {
                            finalize(runResultHtml(r), 'Import complete', 'success');
                            BPS.confetti();
                        }
                    }).catch(function (err) {
                        if (importState.finished) return;
                        finalize(
                            '<div style="color:var(--bps-error)">' + esc(err.message || 'Import failed') + '</div>',
                            err.message || 'Import failed',
                            'error'
                        );
                    });
                },
            });
        }
    });

    // ----- Find & Replace -----
    function frCollect() {
        var find    = /** @type {HTMLInputElement} */ (document.getElementById('bps-fr-find') || {}).value || '';
        var replace = /** @type {HTMLInputElement} */ (document.getElementById('bps-fr-replace') || {}).value || '';
        var regex   = !!/** @type {HTMLInputElement} */ (document.getElementById('bps-fr-regex') || {}).checked;
        var scopes  = Array.from(document.querySelectorAll('.bps-fr-scope:checked')).map(function (c) { return /** @type {HTMLInputElement} */ (c).value; });
        return { find: find, replace: replace, regex: regex, scopes: scopes };
    }
    /**
     * @param {{ error: any; matched_posts: any; replacements: any; samples: any[]; }} r
     * @param {any} dry
     */
    function frResultHtml(r, dry) {
        if (r && r.error) {
            return '<div style="color:var(--bps-error)">' + esc(r.error) + '</div>';
        }
        var html = '';
        var banner = '<div class="bps-stats-banner">' +
            '<div><div class="bps-stat-num">' + (r.matched_posts || 0) + '</div><div class="bps-stat-name">Rows touched</div></div>' +
            '<div><div class="bps-stat-num">' + (r.replacements || 0) + '</div><div class="bps-stat-name">Replacements</div></div>' +
            '<div><div class="bps-stat-num">' + (r.samples ? r.samples.length : 0) + '</div><div class="bps-stat-name">Sample diffs</div></div>' +
            '</div>';
        var pillType = dry ? 'idle' : 'saved';
        var pillText = dry ? 'Dry-run: no changes made' : 'Applied';
        html += '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px"><span class="bps-pill" data-state="' + pillType + '"><span class="bps-dot"></span>' + pillText + '</span></div>';
        html += banner;
        if (r.samples && r.samples.length) {
            html += '<table class="bps-fr-result-table"><thead><tr><th style="width:120px">Field</th><th>Before</th><th>After</th></tr></thead><tbody>';
            r.samples.forEach(function (/** @type {{ field: any; before: any; after: any; }} */ s) {
                html += '<tr><td><code>' + esc(s.field) + '</code></td>' +
                        '<td><span class="bps-fr-before">' + esc(s.before) + '</span></td>' +
                        '<td><span class="bps-fr-after">' + esc(s.after) + '</span></td></tr>';
            });
            html += '</tbody></table>';
        }
        return html;
    }
    /**
     * @param {boolean} dry
     */
    function frRun(dry) {
        var p = frCollect();
        if (!p.find) return BPS.toast('Enter something to find', 'warning');
        if (!p.scopes.length) return BPS.toast('Pick at least one place to look', 'warning');
        var btn = /** @type {HTMLInputElement} */ (document.getElementById(dry ? 'bps-fr-preview' : 'bps-fr-apply'));
        btn.disabled = true; btn.setAttribute('aria-busy', 'true');
        var host = /** @type {HTMLElement} */ (document.getElementById('bps-fr-result'));
        host.innerHTML = '<div class="bps-card-meta"><span class="bps-spin"></span> Working…</div>';
        BPS.rest('/tools/find-replace', { method: 'POST', data: Object.assign({ dry_run: dry }, p) })
            .then(function (r) { host.innerHTML = frResultHtml(r, dry); })
            .catch(function (e) { host.innerHTML = '<div style="color:var(--bps-error)">' + esc(e.message || 'Failed') + '</div>'; })
            .then(function () { btn.disabled = false; btn.removeAttribute('aria-busy'); });
    }
    document.addEventListener('click', function (e) {
        if (/** @type {HTMLElement} */ (e.target).id === 'bps-fr-preview') frRun(true);
        if (/** @type {HTMLElement} */ (e.target).id === 'bps-fr-apply') {
            BPS.modal({
                title: i18n.fr_confirm_title || 'Apply find & replace?',
                body: '<p>' + (i18n.fr_confirm_body || 'This will modify your database. Run a dry-run first if you have not. Continue?') + '</p>',
                okLabel: i18n.fr_confirm_ok || 'Apply changes',
                cancelLabel: i18n.cancel || 'Cancel',
                onOk: function (close) { close(true); frRun(false); },
            });
        }
    });

    // ----- CSV redirect import -----
    document.addEventListener('click', function (e) {
        if (/** @type {HTMLElement} */ (e.target).id !== 'bps-csv-import-btn') return;
        var ta = /** @type {HTMLInputElement} */ (document.getElementById('bps-csv-textarea'));
        var csv = ta ? ta.value : '';
        if (!csv.trim()) return BPS.toast('Paste CSV first', 'warning');
        var code = parseInt(/** @type {HTMLInputElement} */ (document.getElementById('bps-csv-default-code') || {}).value || '301', 10);
        /** @type {HTMLInputElement} */ (e.target).disabled = true; /** @type {HTMLElement} */ (e.target).setAttribute('aria-busy', 'true');
        var host = /** @type {HTMLElement} */ (document.getElementById('bps-csv-result'));
        host.innerHTML = '<div class="bps-card-meta"><span class="bps-spin"></span> Importing…</div>';
        BPS.rest('/tools/redirects/import-csv', { method: 'POST', data: { csv: csv, default_code: code } })
            .then(function (r) {
                host.innerHTML = '<p>Imported <strong>' + (r.ok || 0) + '</strong> · Failed <strong>' + (r.fail || 0) + '</strong>.</p>';
                BPS.toast('Imported ' + (r.ok || 0) + ' redirects', 'success');
            })
            .catch(function (err) { host.innerHTML = '<div style="color:var(--bps-error)">' + esc(err.message || 'Failed') + '</div>'; })
            .then(function () { /** @type {HTMLInputElement} */ (e.target).disabled = false; /** @type {HTMLElement} */ (e.target).removeAttribute('aria-busy'); });
    });

    // ----- Settings IO -----
    document.addEventListener('click', function (e) {
        if (/** @type {HTMLElement} */ (e.target).id !== 'bps-settings-import-btn') return;
        var ta = /** @type {HTMLInputElement} */ (document.getElementById('bps-settings-json'));
        var json = ta ? ta.value : '';
        if (!json.trim()) return BPS.toast('Paste settings JSON first', 'warning');
        /** @type {HTMLInputElement} */ (e.target).disabled = true; /** @type {HTMLElement} */ (e.target).setAttribute('aria-busy', 'true');
        var host = /** @type {HTMLElement} */ (document.getElementById('bps-settings-import-result'));
        host.innerHTML = '<div class="bps-card-meta"><span class="bps-spin"></span> Importing…</div>';
        BPS.rest('/tools/settings/import', { method: 'POST', data: { json: json } })
            .then(function (r) {
                if (r.ok) {
                    host.innerHTML = '<p>Imported <strong>' + (r.imported || 0) + '</strong> settings.</p>';
                    BPS.toast('Settings imported', 'success');
                } else {
                    host.innerHTML = '<div style="color:var(--bps-error)">' + esc(r.error || 'Invalid JSON') + '</div>';
                }
            })
            .catch(function (err) { host.innerHTML = '<div style="color:var(--bps-error)">' + esc(err.message || 'Failed') + '</div>'; })
            .then(function () { /** @type {HTMLInputElement} */ (e.target).disabled = false; /** @type {HTMLElement} */ (e.target).removeAttribute('aria-busy'); });
    });

    // ----- Drop-zone wiring -----
    /**
     * @param {string} zoneId
     * @param {string} fileId
     * @param {string} targetTextareaId
     */
    function bindDropzone(zoneId, fileId, targetTextareaId) {
        var zone = /** @type {HTMLElement} */ (document.getElementById(zoneId));
        var file = /** @type {HTMLInputElement} */ (document.getElementById(fileId));
        var ta   = /** @type {HTMLInputElement} */ (document.getElementById(targetTextareaId));
        if (!zone || !file || !ta) return;
        /**
         * @param {File | null | undefined} f
         */
        function readFile(f) {
            if (!f) return;
            var reader = new FileReader();
            reader.onload = function (ev) {
                ta.value = String(/** @type {FileReader} */ (ev.target).result || '');
                BPS.toast('File loaded: ' + f.name, 'success');
            };
            reader.readAsText(f);
        }
        file.addEventListener('change', function () { readFile(file.files && file.files[0]); });
        ['dragenter','dragover'].forEach(function (n) {
            zone.addEventListener(n, function (e) { e.preventDefault(); zone.classList.add('is-dragover'); });
        });
        ['dragleave','drop'].forEach(function (n) {
            zone.addEventListener(n, function (e) { e.preventDefault(); zone.classList.remove('is-dragover'); });
        });
        zone.addEventListener('drop', function (e) {
            var f = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
            if (f) readFile(f);
        });
    }
    bindDropzone('bps-csv-dropzone',      'bps-csv-file',      'bps-csv-textarea');
    bindDropzone('bps-settings-dropzone', 'bps-settings-file', 'bps-settings-json');

    // ----- Orphans + link suggestions -----
    // Renders the suggestion list with a per-row "Apply" button + a status banner above.
    //   meta.autolinked  - number of source posts the SERVER already wired during the call
    //                      (only > 0 when the global Orphan auto-link toggle is on)
    //   meta.autolink_on - current state of the global Orphan auto-link toggle
    //   meta.orphanId    - the orphan post id, threaded into per-row Apply buttons so they
    //                      know which orphan↔source pair to wire
    /**
     * @param {HTMLTableCellElement | null} cell
     * @param {any[]} sugs
     * @param {string} headingHtml
     * @param {string} emptyMsg
     * @param {{ orphanId?: any; autolinked?: any; autolink_on?: any; }} meta
     */
    function renderSuggestions(cell, sugs, headingHtml, emptyMsg, meta) {
        meta = meta || {};
        if (!sugs.length) { /** @type {HTMLTableCellElement} */ (cell).innerHTML = '<em class="bps-card-meta">' + emptyMsg + '</em>'; return; }
        var html = '';

        // Status banner - make the silent server-side wiring visible to the user.
        if (meta.autolinked > 0) {
            html += '<div class="bps-orphan-apply-banner" data-state="success">'
                +    '<strong>✓ Auto-linked from ' + meta.autolinked + ' source post' + (meta.autolinked === 1 ? '' : 's') + '.</strong> '
                +    '<span class="bps-card-meta">Search engines now see this page as no longer orphaned. Reload the dashboard for an updated count.</span>'
                +  '</div>';
        } else if (meta.autolink_on) {
            html += '<div class="bps-orphan-apply-banner" data-state="info">'
                +    '<span class="bps-card-meta">Auto-link is on but the top candidates are already at their per-source cap. Pick another source below and click <strong>Apply</strong>, or run <strong>Wire up all orphans</strong> for full-site coverage.</span>'
                +  '</div>';
        } else {
            html += '<div class="bps-orphan-apply-banner" data-state="warn">'
                +    '<strong>Orphan auto-link is off.</strong> '
                +    '<span class="bps-card-meta">Click <strong>Apply</strong> on a suggestion below to turn the feature on and wire that source post. The orphan stops being an orphan as soon as one inbound link renders.</span>'
                +  '</div>';
        }

        html += '<div class="bps-card-meta">' + headingHtml + '</div><ul class="bps-orphan-sug-list">';
        sugs.forEach(function (/** @type {{ id: string; anchor: any; reason: any; url: any; title: any; }} */ s) {
            var sid = parseInt(s.id, 10) || 0;
            var anchor = s.anchor ? ', anchor: <strong>' + esc(s.anchor) + '</strong>' : '';
            var reason = s.reason ? ' <span class="bps-card-meta">(' + esc(s.reason) + ')</span>' : '';
            var applyBtn = (sid > 0 && meta.orphanId > 0)
                ? '<button type="button" class="bps-btn bps-orphan-apply-one" data-source-id="' + sid + '" data-orphan-id="' + meta.orphanId + '">Apply</button>'
                : '';
            html += '<li>'
                +     '<div class="bps-orphan-sug-text">'
                +       '<a href="' + esc(s.url) + '" target="_blank">' + esc(s.title) + '</a>' + anchor + reason
                +     '</div>'
                +     applyBtn
                +   '</li>';
        });
        html += '</ul>';
        /** @type {HTMLTableCellElement} */ (cell).innerHTML = html;
    }

    /**
     * @param {Element} row
     * @param {string} state
     * @param {string} label
     */
    function setRowPill(row, state, label) {
        var pill = /** @type {HTMLElement} */ (row.querySelector('.bps-orphan-row-pill'));
        if (!pill) return;
        pill.dataset.state = state;
        pill.textContent = label;
        pill.hidden = false;
    }

    /**
     * @param {string | number} id
     */
    function showResultRow(id) {
        var resultRow = /** @type {HTMLElement} */ (document.querySelector('.bps-orphan-results[data-for="' + id + '"]'));
        if (!resultRow) return null;
        resultRow.hidden = false;
        return resultRow.querySelector('td');
    }

    /**
     * @param {HTMLButtonElement} btn
     * @param {string} endpoint
     * @param {string} busyMsg
     * @param {string} headingHtml
     * @param {string} emptyMsg
     * @param {{ mode: string; } | undefined} [data]
     */
    function runOrphanSuggestions(btn, endpoint, busyMsg, headingHtml, emptyMsg, data) {
        var id = parseInt(/** @type {string} */ (btn.dataset.id), 10) || 0;
        var cell = /** @type {HTMLTableCellElement} */ (showResultRow(id));
        if (!cell) return;
        btn.disabled = true; btn.setAttribute('aria-busy', 'true');
        cell.innerHTML = '<div class="bps-card-meta"><span class="bps-spin"></span> ' + busyMsg + '</div>';
        BPS.rest(endpoint + id, { method: 'POST', data: data || {} })
            .then(function (res) {
                renderSuggestions(cell, res.suggestions || [], headingHtml, emptyMsg, {
                    orphanId:    id,
                    autolinked:  parseInt((res && res.autolinked) || 0, 10),
                    autolink_on: !!(res && res.autolink_on),
                });
                // Sync the row pill so the table also reflects wired state without expanding.
                var row = document.querySelector('#bps-orphans-table tbody tr[data-id="' + id + '"]');
                if (row) {
                    var wired = parseInt((res && res.autolinked) || 0, 10);
                    if (wired > 0) setRowPill(row, 'saved', '✓ wired ' + wired);
                    else if ((res && res.suggestions || []).length) setRowPill(row, 'ready', (res.suggestions.length) + ' suggested');
                    else setRowPill(row, 'failed', 'no matches');
                }
            })
            .catch(function (err) { cell.innerHTML = '<div style="color:var(--bps-error)">' + esc(err.message || 'Request failed') + '</div>'; })
            .then(function () { btn.disabled = false; btn.removeAttribute('aria-busy'); });
    }

    // Per-suggestion Apply - wires the source→orphan auto-link via the /orphans/wire-one
    // endpoint. Also enables the global toggle on first click so the rendered output actually
    // shows up on the front-end (otherwise the meta would be written but the_content filter
    // would skip it).
    document.addEventListener('click', function (e) {
        var applyBtn = /** @type {HTMLElement} */ /** @type {HTMLInputElement} */ ((/** @type {HTMLElement} */ (e.target)).closest('.bps-orphan-apply-one'));
        if (!applyBtn) return;
        var sourceId = parseInt(/** @type {string} */ (applyBtn.dataset.sourceId), 10) || 0;
        var orphanId = parseInt(/** @type {string} */ (applyBtn.dataset.orphanId), 10) || 0;
        if (!sourceId || !orphanId) return;
        applyBtn.disabled = true; applyBtn.setAttribute('aria-busy', 'true');
        var origText = applyBtn.textContent;
        applyBtn.textContent = '…';
        BPS.rest('/orphans/wire-one', { method: 'POST', data: { source_id: sourceId, orphan_id: orphanId, enable: true } })
            .then(function (r) {
                if (r && r.ok) {
                    applyBtn.textContent = '✓ Applied';
                    applyBtn.classList.add('bps-btn-success');
                    var msg = r.enabled_now
                        ? 'Auto-link enabled and source post wired'
                        : 'Source post wired';
                    BPS.toast(msg, 'success');
                    // Update the orphan row pill so the table reflects the new state without a reload.
                    var row = document.querySelector('#bps-orphans-table tbody tr[data-id="' + orphanId + '"]');
                    if (row) setRowPill(row, 'saved', '✓ wired');
                } else if (r && r.source_at_cap) {
                    applyBtn.textContent = 'Source full';
                    BPS.toast('That source post is already at its 5-target cap: try another suggestion.', 'warning');
                } else {
                    applyBtn.textContent = origText;
                    applyBtn.disabled = false;
                    BPS.toast('Apply failed', 'error');
                }
            })
            .catch(function (err) {
                applyBtn.textContent = origText;
                applyBtn.disabled = false;
                BPS.toast((err && err.message) || 'Apply failed', 'error');
            })
            .then(function () { applyBtn.removeAttribute('aria-busy'); });
    });

    document.addEventListener('click', function (e) {
        var aiBtn = /** @type {HTMLElement} */ (e.target).closest('.bps-orphan-suggest');
        if (aiBtn) {
            runOrphanSuggestions(/** @type {HTMLButtonElement} */ (aiBtn),
                '/ai/internal-links/',
                'Asking AI for link suggestions…',
                'AI-suggested source posts to link FROM:',
                'No good link candidates returned.',
                { mode: 'ai' }
            );
            return;
        }
        var simBtn = /** @type {HTMLElement} */ (e.target).closest('.bps-orphan-similar');
        if (simBtn) {
            runOrphanSuggestions(/** @type {HTMLButtonElement} */ (simBtn),
                '/orphans/similar/',
                'Scanning your posts for keyword matches…',
                'Posts that mention this orphan\'s title. Link FROM these:',
                'No keyword matches found. Try AI suggestions instead.'
            );
        }
    });

    // ----- Bulk orphan actions -----
    // Heuristic mode uses a server-side batch endpoint (one HTTP call per ~25 orphans);
    // AI mode falls back to per-orphan calls because each call hits a third-party API.
    var orphanBulkState = { running: false, cancelled: false };

    /**
     * @param {{ disable: any; showProgress: any; showWired?: any; }} opts
     */
    function setBulkUiState(opts) {
        ['bps-orphan-bulk-similar','bps-orphan-bulk-ai','bps-orphan-bulk-wire','bps-orphan-expand-all','bps-orphan-collapse-all'].forEach(function (id) {
            var b = /** @type {HTMLInputElement} */ (document.getElementById(id));
            if (b) b.disabled = !!opts.disable;
        });
        var stopBtn = /** @type {HTMLInputElement} */ (document.getElementById('bps-orphan-bulk-stop'));
        if (stopBtn) {
            stopBtn.hidden = !opts.disable;
            // Reset to fresh state at run start; finish() leaves it hidden.
            if (opts.disable) { stopBtn.disabled = false; stopBtn.textContent = 'Stop'; }
        }
        var prog = document.getElementById('bps-orphan-bulk-progress');
        if (prog) prog.hidden = !opts.showProgress;
        var wiredWrap = document.getElementById('bps-orphan-bulk-wired-wrap');
        if (wiredWrap) wiredWrap.hidden = !opts.showWired;
    }

    /**
     * @param {number} done
     * @param {number} total
     * @param {number} found
     * @param {number} empty
     */
    function updateBulkProgress(done, total, found, empty) {
        var pct = total > 0 ? Math.round((done / total) * 100) : 0;
        var fill = document.getElementById('bps-orphan-bulk-bar-fill');
        if (fill) fill.style.width = pct + '%';
        var statusEl = document.getElementById('bps-orphan-bulk-status');
        if (statusEl) statusEl.textContent = 'Processing ' + done + ' / ' + total + ' (' + pct + '%)';
        var foundEl = document.getElementById('bps-orphan-bulk-found');
        if (foundEl) foundEl.textContent = String(found);
        var emptyEl = document.getElementById('bps-orphan-bulk-empty');
        if (emptyEl) emptyEl.textContent = String(empty);
    }

    // Bulk renderer - threads the orphan id (and autolink state read from the table data
    // attribute) through so per-suggestion Apply buttons still work for rows populated by
    // bulk runs. Bulk endpoints don't return per-orphan autolinked count, so we leave that
    // as 0 - the banner will say "click Apply" or "auto-link on" accordingly.
    /**
     * @param {string | number} id
     * @param {any[]} sugs
     * @param {string} heading
     * @param {string} emptyMsg
     * @param {{ autolinked: number; autolink_on: boolean; } | undefined} [extra]
     */
    function applyResultToRow(id, sugs, heading, emptyMsg, extra) {
        var row = document.querySelector('#bps-orphans-table tbody tr[data-id="' + id + '"]');
        var cell = showResultRow(id);
        var hasSugs = Array.isArray(sugs) && sugs.length > 0;
        var bar = document.getElementById('bps-orphan-bulk-bar');
        var autolinkOn = bar ? bar.dataset.autolink === '1' : false;
        var meta = Object.assign({
            orphanId:    id,
            autolinked:  0,
            autolink_on: autolinkOn,
        }, extra || {});
        if (cell) renderSuggestions(cell, sugs || [], heading, emptyMsg, meta);
        if (row) {
            if (meta.autolinked > 0) setRowPill(row, 'saved', '✓ wired ' + meta.autolinked);
            else if (hasSugs) setRowPill(row, 'ready', sugs.length + ' suggested');
            else setRowPill(row, 'failed', 'no matches');
        }
        return hasSugs;
    }

    function bulkRunHeuristic() {
        if (orphanBulkState.running) return;
        var rows = Array.from(document.querySelectorAll('#bps-orphans-table tbody tr[data-id]'));
        if (!rows.length) { BPS.toast('No orphans to process', 'info'); return; }

        orphanBulkState.running = true;
        orphanBulkState.cancelled = false;
        setBulkUiState({ disable: true, showProgress: true });

        var ids = rows.map(function (r) { return parseInt(/** @type {string} */ (/** @type {HTMLElement} */ (r).dataset.id), 10); }).filter(Boolean);
        var total = ids.length;
        var done = 0, found = 0, emptyCount = 0;
        var batchSize = 25;
        var heading = 'Posts that mention this orphan\'s title. Link FROM these:';
        var emptyMsg = 'No keyword matches found.';

        updateBulkProgress(0, total, 0, 0);

        // When auto-link is ON this button is labeled "Preview suggestions only" - it must
        // never write live auto-links (the dedicated Wire button does that). wire:false
        // tells the endpoint to compute + cache suggestions without touching targets.
        var bulkBar = document.getElementById('bps-orphan-bulk-bar');
        var previewOnly = !!(bulkBar && bulkBar.dataset.autolink === '1');

        function nextBatch() {
            if (orphanBulkState.cancelled || done >= total) return finish();
            var slice = ids.slice(done, done + batchSize);
            BPS.rest('/orphans/similar/bulk', { method: 'POST', data: { ids: slice, wire: !previewOnly } })
                .then(function (res) {
                    var results = (res && res.results) || {};
                    slice.forEach(function (id) {
                        var sugs = results[id] || [];
                        if (applyResultToRow(id, sugs, heading, emptyMsg)) found++; else emptyCount++;
                    });
                    done += slice.length;
                    updateBulkProgress(done, total, found, emptyCount);
                    // Tiny gap to keep the DB calm on shared hosting.
                    setTimeout(nextBatch, 60);
                })
                .catch(function (err) {
                    BPS.toast(err.message || 'Bulk scan failed', 'error');
                    finish();
                });
        }

        function finish() {
            orphanBulkState.running = false;
            setBulkUiState({ disable: false, showProgress: true });
            var statusEl = document.getElementById('bps-orphan-bulk-status');
            if (statusEl) {
                statusEl.textContent = orphanBulkState.cancelled
                    ? 'Stopped at ' + done + ' / ' + total
                    : 'Done: scanned ' + done + ' orphan' + (done === 1 ? '' : 's');
            }
            BPS.toast(orphanBulkState.cancelled
                ? ('Stopped: ' + found + ' had suggestions')
                : ('Done: ' + found + ' had suggestions, ' + emptyCount + ' had no keyword match'),
                orphanBulkState.cancelled ? 'info' : 'success', 6000);
        }

        nextBatch();
    }

    function bulkRunAi() {
        if (orphanBulkState.running) return;
        var rows = Array.from(document.querySelectorAll('#bps-orphans-table tbody tr[data-id]'));
        if (!rows.length) { BPS.toast('No orphans to process', 'info'); return; }

        orphanBulkState.running = true;
        orphanBulkState.cancelled = false;
        setBulkUiState({ disable: true, showProgress: true });

        var total = rows.length;
        var i = 0, found = 0, emptyCount = 0;
        var heading = 'AI-suggested source posts to link FROM:';
        var emptyMsg = 'No good link candidates returned.';

        updateBulkProgress(0, total, 0, 0);

        function next() {
            if (orphanBulkState.cancelled || i >= total) return finish();
            var row = /** @type {HTMLElement} */ (rows[i++]);
            var id = /** @type {string} */ (row.dataset.id);
            // Only scroll when the row is actually offscreen; scrolling on every iteration
            // fights the user (especially on mobile where the smooth scroll takes ~300 ms).
            try {
                var r = row.getBoundingClientRect();
                if (r.bottom < 0 || r.top > window.innerHeight) {
                    row.scrollIntoView({ block: 'center', behavior: 'smooth' });
                }
            } catch (_) {}
            var cell = showResultRow(id);
            if (cell) cell.innerHTML = '<div class="bps-card-meta"><span class="bps-spin"></span> Asking AI…</div>';
            BPS.rest('/ai/internal-links/' + id, { method: 'POST', data: { mode: 'ai' } })
                .then(function (res) {
                    var meta = {
                        autolinked:  parseInt((res && res.autolinked) || 0, 10),
                        autolink_on: !!(res && res.autolink_on),
                    };
                    if (applyResultToRow(id, (res && res.suggestions) || [], heading, emptyMsg, meta)) found++;
                    else emptyCount++;
                })
                .catch(function (err) {
                    if (cell) cell.innerHTML = '<div style="color:var(--bps-error)">' + esc(err.message || 'Request failed') + '</div>';
                    setRowPill(row, 'failed', 'error');
                    emptyCount++;
                })
                .then(function () {
                    updateBulkProgress(i, total, found, emptyCount);
                    setTimeout(next, 250);
                });
        }

        function finish() {
            orphanBulkState.running = false;
            setBulkUiState({ disable: false, showProgress: true });
            var statusEl = document.getElementById('bps-orphan-bulk-status');
            if (statusEl) {
                statusEl.textContent = orphanBulkState.cancelled
                    ? 'Stopped at ' + i + ' / ' + total
                    : 'Done: ' + i + ' orphans queried';
            }
            BPS.toast(orphanBulkState.cancelled
                ? ('Stopped: ' + found + ' had suggestions')
                : ('Done: ' + found + ' had suggestions, ' + emptyCount + ' had no good match'),
                orphanBulkState.cancelled ? 'info' : 'success', 6000);
        }

        next();
    }

    // "Wire up all orphans" - operates on the FULL server-side orphan list (not just the
    // 500-row visible slice). Polls /orphans/wire-step until done. Each batch caches
    // suggestions and (when the autolink toggle is on) writes `_bps_autolink_targets`,
    // which is what actually drops the dashboard orphan count.
    function bulkRunWire() {
        if (orphanBulkState.running) return;
        orphanBulkState.running = true;
        orphanBulkState.cancelled = false;
        setBulkUiState({ disable: true, showProgress: true, showWired: true });

        var offset = 0;
        var batchSize = 25;
        var total = 0;
        var found = 0, emptyCount = 0, wired = 0;
        // Initial UI - total fills in after the first response.
        updateBulkProgress(0, 0, 0, 0);
        var wiredEl = document.getElementById('bps-orphan-bulk-wired');
        if (wiredEl) wiredEl.textContent = '0';

        function next() {
            if (orphanBulkState.cancelled) return finish();
            BPS.rest('/orphans/wire-step', { method: 'POST', data: { offset: offset, size: batchSize } })
                .then(function (res) {
                    res = res || {};
                    total = res.total || total;
                    found += parseInt(res.with_suggestions || 0, 10);
                    emptyCount += parseInt(res.no_matches || 0, 10);
                    wired += parseInt(res.newly_wired || 0, 10);
                    offset = parseInt(res.done || (offset + batchSize), 10);
                    updateBulkProgress(offset, total, found, emptyCount);
                    if (wiredEl) wiredEl.textContent = String(wired);
                    if (offset >= total) return finish();
                    setTimeout(next, 80);
                })
                .catch(function (err) {
                    BPS.toast((err && err.message) || 'Wire-up failed', 'error');
                    finish();
                });
        }

        function finish() {
            orphanBulkState.running = false;
            setBulkUiState({ disable: false, showProgress: true, showWired: true });
            var statusEl = document.getElementById('bps-orphan-bulk-status');
            if (statusEl) {
                statusEl.textContent = orphanBulkState.cancelled
                    ? 'Stopped at ' + offset + ' / ' + total
                    : 'Done: wired ' + wired + ' / ' + total + ' orphans (' + emptyCount + ' had no keyword match)';
            }
            BPS.toast(orphanBulkState.cancelled
                ? ('Stopped: ' + wired + ' orphans wired so far')
                : ('Done: ' + wired + ' orphans now have inbound auto-links. Reload the dashboard to see the updated count.'),
                orphanBulkState.cancelled ? 'info' : 'success', 7000);
        }

        next();
    }

    /**
     * @param {boolean} show
     */
    function toggleAllResultRows(show) {
        document.querySelectorAll('#bps-orphans-table tbody tr.bps-orphan-results').forEach(function (tr) {
            /** @type {HTMLElement} */ (tr).hidden = !show;
        });
        var ex = document.getElementById('bps-orphan-expand-all');
        var co = document.getElementById('bps-orphan-collapse-all');
        if (ex) ex.hidden = !!show;
        if (co) co.hidden = !show;
    }

    document.addEventListener('click', function (e) {
        var stopHit = /** @type {HTMLElement} */ /** @type {HTMLInputElement} */ ((/** @type {HTMLElement} */ (e.target)).closest('#bps-orphan-bulk-stop'));
        if (stopHit) {
            // Acknowledge the click immediately - heuristic batches resume in 60 ms but the
            // per-orphan AI request can take 30+ seconds, during which the button used to
            // look frozen.
            orphanBulkState.cancelled = true;
            stopHit.disabled = true;
            stopHit.textContent = 'Stopping…';
            var statusEl = document.getElementById('bps-orphan-bulk-status');
            if (statusEl) statusEl.textContent = 'Stopping after current request…';
            return;
        }
        if (/** @type {HTMLElement} */ (e.target).closest('#bps-orphan-expand-all'))   { toggleAllResultRows(true);  return; }
        if (/** @type {HTMLElement} */ (e.target).closest('#bps-orphan-collapse-all')) { toggleAllResultRows(false); return; }
        if (/** @type {HTMLElement} */ (e.target).closest('#bps-orphan-bulk-wire')) {
            var bar = document.getElementById('bps-orphan-bulk-bar');
            var totalCount = bar ? parseInt(bar.dataset.total || '0', 10) : 0;
            BPS.modal({
                title: 'Wire up auto-links for every orphan?',
                body: '<p>For each of your <strong>' + totalCount + '</strong> orphans we\'ll find similar source posts (heuristic: no AI calls) and write the auto-link metadata so search engines see them as no longer orphaned.</p><p>This is safe: nothing is written into your post content. Auto-links render via <code>the_content</code> and disappear if you toggle the feature off.</p>',
                okLabel: 'Wire up all orphans',
                cancelLabel: 'Cancel',
                onOk: function (close) { close(true); bulkRunWire(); },
            });
            return;
        }
        if (/** @type {HTMLElement} */ (e.target).closest('#bps-orphan-bulk-similar')) {
            bulkRunHeuristic();
            return;
        }
        if (/** @type {HTMLElement} */ (e.target).closest('#bps-orphan-bulk-ai')) {
            BPS.modal({
                title: 'Run AI suggestions for every orphan?',
                body: '<p>This will make <strong>one AI call per orphan page</strong> using your configured provider. Cost depends on your provider\'s pricing: most providers charge per token.</p><p>Continue?</p>',
                okLabel: 'Yes, run AI for all',
                cancelLabel: 'Cancel',
                onOk: function (close) {
                    close(true);
                    bulkRunAi();
                },
            });
        }
    });
})();
