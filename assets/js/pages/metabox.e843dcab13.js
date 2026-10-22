(function () {
    'use strict';
    if (!window.BPS) return;

    var box = /** @type {HTMLElement} */ (document.querySelector('.bps-metabox'));
    if (!box) return;

    var postId = box.dataset.postId;
    var titleInput = /** @type {HTMLInputElement} */ (document.getElementById('bps_seo_title'));
    var descInput = /** @type {HTMLInputElement} */ (document.getElementById('bps_meta_desc'));
    var serpTitle = document.getElementById('bps-serp-title');
    var serpDesc = document.getElementById('bps-serp-desc');

    // Block editor: the post title lives in the core/editor store, not in a #title
    // input. Gate on the body class - selecting core/editor on a classic screen where
    // the store isn't registered logs errors in recent WP.
    function blockEditor() {
        return !!(document.body && document.body.classList.contains('block-editor-page')
            && window.wp && wp.data && typeof wp.data.select === 'function'
            && wp.data.select('core/editor'));
    }
    function postTitle() {
        if (blockEditor()) {
            var ed = wp.data.select('core/editor');
            if (typeof ed.getEditedPostAttribute === 'function') {
                var t = ed.getEditedPostAttribute('title');
                if (typeof t === 'string') return t;
            }
        }
        var el = /** @type {HTMLInputElement} */ (document.getElementById('title'));
        return el ? el.value : '';
    }

    function updateSerp() {
        if (serpTitle) serpTitle.textContent = (titleInput && titleInput.value) || postTitle();
        if (serpDesc) serpDesc.textContent = (descInput && descInput.value) || '';
    }

    // Keep the SERP preview's fallback title live while the post title is edited.
    if (blockEditor() && typeof wp.data.subscribe === 'function') {
        var lastTitle = postTitle();
        wp.data.subscribe(function () {
            var t = postTitle();
            if (t !== lastTitle) { lastTitle = t; updateSerp(); }
        });
    } else if (document.getElementById('title')) {
        /** @type {HTMLElement} */ (document.getElementById('title')).addEventListener('input', updateSerp);
    }

    if (titleInput) {
        titleInput.addEventListener('input', updateSerp);
        BPS.bindCounter(titleInput, /** @type {HTMLElement} */ (document.getElementById('bps_seo_title_count')), 30, 60);
    }
    if (descInput) {
        descInput.addEventListener('input', updateSerp);
        BPS.bindCounter(descInput, /** @type {HTMLElement} */ (document.getElementById('bps_meta_desc_count')), 120, 160);
    }
    updateSerp();

    box.addEventListener('click', function (e) {
        var btn = /** @type {HTMLElement} */ /** @type {HTMLInputElement} */ ((/** @type {HTMLElement} */ (e.target)).closest('.bps-regen'));
        if (!btn) return;
        var field = btn.dataset.field;
        var origText = btn.textContent;
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        btn.textContent = '…';

        var mode = (window.bpsCore && window.bpsCore.opt_mode) || 'heuristic';
        BPS.rest('/posts/' + postId + '/regenerate', { method: 'POST', data: { field: field, mode: mode } })
            .then(function (r) {
                if (r && r.error === 'no_provider') {
                    BPS.modal({
                        title: 'Add an AI provider first',
                        body: '<p>' + (r.message || 'No AI provider configured.') + '</p>',
                        okLabel: 'Open settings',
                        cancelLabel: 'Not now',
                        onOk: function (close) { window.location.href = r.settings_url; close(true); },
                    });
                    return;
                }
                if (!r.ok) { BPS.toast('No suggestion produced', 'warning'); return; }
                var input = /** @type {HTMLInputElement} */ (box.querySelector('[name="bps_' + field + '"]'));
                if (input) {
                    input.value = r.value;
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                }
                if (r.fallback) {
                    BPS.toast('AI was unavailable: used the built-in heuristic instead', 'info', 5000);
                } else if (r.downgraded) {
                    BPS.toast('No AI provider configured: used the built-in heuristic', 'info', 5000);
                } else {
                    BPS.toast('Suggestion ready', 'success');
                }
            })
            .catch(function (e) { BPS.toast(e.message || 'Failed', 'error'); })
            .then(function () {
                btn.disabled = false;
                btn.removeAttribute('aria-busy');
                btn.textContent = origText;
            });
    });

    /**
     * @param {unknown} s
     */
    function escHtml(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (/** @type {string} */ c) { return /** @type {Record<string, string>} */ ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; });
    }

    // ---- AI helper buttons ----
    var aiResult = document.getElementById('bps-ai-result');
    /**
     * @param {HTMLButtonElement} btn
     * @param {boolean} busy
     * @param {string | undefined} [busyText]
     */
    function aiBusy(btn, busy, busyText) {
        btn.disabled = !!busy;
        if (busy) {
            if (!btn.dataset.origText) btn.dataset.origText = btn.textContent;
            btn.setAttribute('aria-busy', 'true');
            btn.innerHTML = '<span class="bps-loading-dots"><span></span><span></span><span></span></span>&nbsp;' + (busyText || 'Working…');
        } else {
            btn.removeAttribute('aria-busy');
            if (btn.dataset.origText) { btn.textContent = btn.dataset.origText; delete btn.dataset.origText; }
        }
    }
    /**
     * @param {string} html
     */
    function showAi(html) { if (aiResult) aiResult.innerHTML = html; }
    /**
     * @param {string} label
     */
    function aiThinking(label) {
        showAi('<span class="bps-loading-dots"><span></span><span></span><span></span></span> &nbsp;<span class="bps-card-meta">' + escHtml(label) + '</span>');
    }
    /**
     * @param {{ message: any; code: any; data: { settings_url: any; }; }} err
     */
    function handleAiError(err) {
        var msg = (err && err.message) || 'AI call failed';
        var code = err && err.code;
        if (code === 'no_provider' || /no provider/i.test(msg)) {
            var dest = (err && err.data && err.data.settings_url)
                || ((window.bpsCore && window.bpsCore.admin_url ? window.bpsCore.admin_url : '') + 'admin.php?page=binaryph-seo-settings&tab=ai-search');
            BPS.modal({
                title: 'No AI provider configured',
                body: '<p>' + escHtml(msg) + '</p><p>Add an API key under <strong>Settings → AI & Search</strong>. The plugin runs on <strong>your</strong> own account.</p>',
                okLabel: 'Open settings',
                cancelLabel: 'Not now',
                onOk: function (close) { window.location.href = dest; close(true); },
            });
            showAi('');
            return;
        }
        showAi('<div style="color:var(--bps-error)">' + escHtml(msg) + '</div>');
    }

    box.addEventListener('click', function (e) {
        // Generate FAQs
        var faqBtn = /** @type {HTMLButtonElement} */ (/** @type {HTMLElement} */ (e.target).closest('.bps-ai-faq'));
        if (faqBtn) {
            aiBusy(faqBtn, true, 'Asking AI'); aiThinking('Asking AI for FAQs based on this post\'s content…');
            BPS.rest('/ai/faq/' + faqBtn.dataset.id, { method: 'POST', data: { mode: (window.bpsCore && window.bpsCore.opt_mode) || 'heuristic' } }).then(function (r) {
                var list = (r && r.faqs) || [];
                if (!list.length) { showAi('<em>AI did not return any FAQs. Make sure the post has substantive content.</em>'); return; }
                var listEl = document.getElementById('bps-faq-list');
                if (listEl) listEl.innerHTML = '';
                list.forEach(function (/** @type {{ q: any; a: any; }} */ f) {
                    var row = document.createElement('div');
                    row.className = 'bps-faq-row';
                    row.style.cssText = 'border:1px solid var(--bps-border);border-radius:8px;padding:10px;margin-bottom:8px';
                    row.innerHTML = '<input type="text" name="bps_faq_q[]" value="' + escHtml(f.q) + '" style="width:100%;margin-bottom:6px">' +
                                    '<textarea name="bps_faq_a[]" rows="2" style="width:100%">' + escHtml(f.a) + '</textarea>' +
                                    '<button type="button" class="bps-btn bps-faq-remove">Remove</button>';
                    if (listEl) listEl.appendChild(row);
                });
                // Open the FAQ <details> if collapsed
                var details = listEl ? listEl.closest('details') : null;
                if (details) details.open = true;
                showAi('<div style="color:var(--bps-success)"><strong>✓</strong> Added ' + list.length + ' FAQs. Scroll down to review, then click <strong>Update</strong> to save.</div>');
            }).catch(handleAiError).then(function () { aiBusy(faqBtn, false); });
            return;
        }

        // Slug
        var slugBtn = /** @type {HTMLButtonElement} */ (/** @type {HTMLElement} */ (e.target).closest('.bps-ai-slug'));
        if (slugBtn) {
            aiBusy(slugBtn, true, 'Asking AI'); aiThinking('Asking AI for a better slug…');
            BPS.rest('/ai/slug/' + slugBtn.dataset.id, { method: 'POST', data: { mode: (window.bpsCore && window.bpsCore.opt_mode) || 'heuristic' } }).then(function (r) {
                var slug = (r && r.slug) || '';
                if (!slug) { showAi('<em>AI returned no slug.</em>'); return; }
                // Block editor: the slug is post state in core/editor (there is no
                // post_name input) - editPost marks it dirty and the next save persists it.
                var useStore = blockEditor() && typeof wp.data.dispatch === 'function';
                var slugInput = /** @type {HTMLInputElement} */ (useStore ? null : (document.getElementById('post_name') || document.querySelector('input[name="post_name"]')));
                var html = '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">' +
                           '<span>Suggested slug:</span> <code>' + escHtml(slug) + '</code>';
                if (useStore || slugInput) html += '<button type="button" class="bps-btn bps-btn-primary" id="bps-apply-slug">Use it</button>';
                else html += '<span class="bps-card-meta">(open the Slug panel in Screen Options to apply it)</span>';
                html += '</div>';
                showAi(html);
                var apply = document.getElementById('bps-apply-slug');
                if (apply) apply.addEventListener('click', function () {
                    if (useStore) {
                        wp.data.dispatch('core/editor').editPost({ slug: slug });
                        BPS.toast('Slug updated: save the post to apply it', 'success');
                    } else if (slugInput) {
                        slugInput.value = slug;
                        BPS.toast('Slug updated', 'success');
                    }
                });
            }).catch(handleAiError).then(function () { aiBusy(slugBtn, false); });
            return;
        }

        // Readability
        var rBtn = /** @type {HTMLButtonElement} */ (/** @type {HTMLElement} */ (e.target).closest('.bps-ai-readability'));
        if (rBtn) {
            aiBusy(rBtn, true, 'Scoring'); aiThinking('Scoring readability and gathering tips…');
            BPS.rest('/ai/readability/' + rBtn.dataset.id, { method: 'POST', data: { mode: (window.bpsCore && window.bpsCore.opt_mode) || 'heuristic' } }).then(function (r) {
                if (!r) { showAi('<em>No score returned.</em>'); return; }
                var pct = r.score || 0;
                var color = pct >= 70 ? 'var(--bps-success)' : (pct >= 50 ? 'var(--bps-warning)' : 'var(--bps-error)');
                var label = pct >= 70 ? 'Easy to read' : (pct >= 50 ? 'Fairly readable' : 'Hard to read');
                var html = '<div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap">' +
                  '<div><strong style="color:' + color + ';font-size:24px">' + pct + '/100</strong>' +
                  ' <span class="bps-card-meta">' + label + (r.flesch ? ' · Flesch ' + r.flesch : '') + '</span></div>' +
                  '<div style="flex:1;min-width:120px"><div class="bps-progress" style="background:var(--bps-surface-3)"><div class="bps-progress-bar" style="width:' + pct + '%"></div></div></div>' +
                  '</div>';
                if (r.tips && r.tips.length) {
                    html += '<ul style="margin:10px 0 0">';
                    r.tips.forEach(function (/** @type {any} */ t) { html += '<li>' + escHtml(t) + '</li>'; });
                    html += '</ul>';
                }
                showAi(html);
            }).catch(handleAiError).then(function () { aiBusy(rBtn, false); });
            return;
        }

        // Internal links - each suggestion gets a "Copy link HTML" button that puts
        // <a href="URL">anchor</a> on the clipboard. Editor-agnostic apply path: works for
        // Gutenberg, Classic Editor, page builders, anything - the user pastes wherever
        // they want the link to live in the post body.
        var iBtn = /** @type {HTMLButtonElement} */ (/** @type {HTMLElement} */ (e.target).closest('.bps-ai-internal'));
        if (iBtn) {
            aiBusy(iBtn, true, 'Searching'); aiThinking('Searching your content for relevant links…');
            BPS.rest('/ai/internal-links/' + iBtn.dataset.id, { method: 'POST', data: { mode: (window.bpsCore && window.bpsCore.opt_mode) || 'heuristic' } }).then(function (r) {
                var sugs = (r && r.suggestions) || [];
                if (!sugs.length) { showAi('<em>No good link candidates found.</em>'); return; }
                var html = '<strong>Suggested links to add:</strong>'
                    + '<p class="bps-card-meta" style="margin:4px 0 6px">Click <strong>Copy link</strong> on a row, then paste into the post body where the anchor text fits naturally.</p>'
                    + '<ul class="bps-ai-internal-list" style="list-style:none;padding-left:0;margin:6px 0 0">';
                sugs.forEach(function (/** @type {{ url: any; title: any; anchor: any; reason: any; }} */ s, /** @type {any} */ idx) {
                    html += '<li style="display:flex;gap:8px;align-items:center;padding:6px 8px;border:1px solid var(--bps-border);border-radius:6px;margin-bottom:4px">'
                        +     '<div style="flex:1;min-width:0;line-height:1.45">'
                        +       '<a href="' + escHtml(s.url) + '" target="_blank">' + escHtml(s.title) + '</a>'
                        +       ', anchor <code>' + escHtml(s.anchor) + '</code>'
                        +       ' <span class="bps-card-meta">(' + escHtml(s.reason) + ')</span>'
                        +     '</div>'
                        +     '<button type="button" class="bps-btn bps-ai-internal-copy" '
                        +       'data-url="' + escHtml(s.url) + '" '
                        +       'data-anchor="' + escHtml(s.anchor || s.title) + '">Copy link</button>'
                        +   '</li>';
                });
                html += '</ul>';
                showAi(html);
            }).catch(handleAiError).then(function () { aiBusy(iBtn, false); });
            return;
        }

        // Copy-link buttons (delegated inside the AI result container).
        var copyBtn = /** @type {HTMLElement} */ (/** @type {HTMLElement} */ (e.target).closest('.bps-ai-internal-copy'));
        if (copyBtn) {
            var url = copyBtn.dataset.url || '';
            var anchor = copyBtn.dataset.anchor || url;
            var snippet = '<a href="' + url + '">' + anchor + '</a>';
            var done = function (/** @type {boolean} */ ok) {
                var orig = copyBtn.dataset.origText || copyBtn.textContent;
                copyBtn.dataset.origText = orig;
                copyBtn.textContent = ok ? '✓ Copied' : '✗ Copy failed';
                if (ok) BPS.toast('Link HTML copied: paste into the post body', 'success');
                else BPS.toast('Could not copy: your browser blocked clipboard access', 'error');
                setTimeout(function () { copyBtn.textContent = orig; }, 1800);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(snippet).then(function () { done(true); }, function () { done(false); });
            } else {
                // Fallback for older browsers without async clipboard API.
                try {
                    var ta = document.createElement('textarea');
                    ta.value = snippet; ta.style.position = 'fixed'; ta.style.opacity = '0';
                    document.body.appendChild(ta); ta.select();
                    var ok = document.execCommand('copy');
                    document.body.removeChild(ta);
                    done(ok);
                } catch (_) { done(false); }
            }
            return;
        }
    });

    // ---- Live JSON-LD validation ----
    (function () {
        var ta = /** @type {HTMLInputElement} */ (document.getElementById('bps_custom_jsonld'));
        var badge = /** @type {HTMLElement} */ (document.getElementById('bps-jsonld-badge'));
        if (!ta || !badge) return;
        function validate() {
            var v = (ta.value || '').trim();
            if (!v) { badge.dataset.state = 'empty'; badge.textContent = 'empty'; return; }
            try { var o = JSON.parse(v); if (typeof o !== 'object' || o === null) throw 0;
                  badge.dataset.state = 'valid'; badge.textContent = '✓ valid JSON'; }
            catch (e) { badge.dataset.state = 'invalid'; badge.textContent = '✗ invalid JSON'; }
        }
        ta.addEventListener('input', validate);
        validate();
    })();

    // FAQ add/remove
    document.addEventListener('click', function (e) {
        if (/** @type {HTMLElement} */ (e.target).id === 'bps-faq-add') {
            var listEl = document.getElementById('bps-faq-list');
            if (!listEl) return;
            var row = document.createElement('div');
            row.className = 'bps-faq-row';
            row.style.cssText = 'border:1px solid var(--bps-border);border-radius:8px;padding:10px;margin-bottom:8px';
            row.innerHTML = '<input type="text" name="bps_faq_q[]" placeholder="Question" style="width:100%;margin-bottom:6px">' +
                            '<textarea name="bps_faq_a[]" rows="2" placeholder="Answer" style="width:100%"></textarea>' +
                            '<button type="button" class="bps-btn bps-faq-remove" style="margin-top:6px">Remove</button>';
            listEl.appendChild(row);
        }
        if (/** @type {HTMLElement} */ (e.target).classList.contains('bps-faq-remove')) {
            var faqRow = /** @type {HTMLElement} */ (e.target).closest('.bps-faq-row');
            if (faqRow) faqRow.remove();
        }
    });
})();
