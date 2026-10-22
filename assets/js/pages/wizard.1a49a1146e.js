(function () {
    'use strict';
    if (!window.BPS) return;

    var i18n = (window.bpsCore && window.bpsCore.i18n) || {};

    /**
     * @param {string} html
     */
    function showResult(html) {
        var el = document.getElementById('bps-wizard-result');
        if (!el) return;
        el.hidden = false;
        el.innerHTML = html;
    }

    // Orphan auto-link consent toggle (same option the dashboard toggle drives).
    var wizAutolink = /** @type {HTMLElement} */ (document.getElementById('bps-wizard-autolink-btn'));
    if (wizAutolink) {
        wizAutolink.addEventListener('click', function () {
            var wrap = /** @type {HTMLElement} */ (wizAutolink.closest('.bps-ai-toggle'));
            var wasOn = wrap && wrap.dataset.state === 'on';
            BPS.rest('/optimize/autolink', { method: 'POST', data: { enabled: !wasOn } }).then(function (res) {
                var on = !!(res && res.enabled);
                if (wrap) wrap.dataset.state = on ? 'on' : 'off';
                wizAutolink.setAttribute('aria-checked', on ? 'true' : 'false');
                var txt = wizAutolink.querySelector('.bps-ai-toggle-text');
                if (txt) txt.textContent = on ? (i18n.on || 'On') : (i18n.off || 'Off');
                BPS.toast(on
                    ? (i18n.autolink_on || 'Auto-link on: the daily automation will wire orphan pages up.')
                    : (i18n.autolink_off || 'Auto-link off.'), 'success', 4000);
            }).catch(BPS.restCatch);
        });
    }

    document.addEventListener('click', function (e) {
        var qs = /** @type {HTMLElement} */ /** @type {HTMLInputElement} */ ((/** @type {HTMLElement} */ (e.target)).closest('#bps-quick-setup'));
        var preset = /** @type {HTMLElement} */ /** @type {HTMLInputElement} */ ((/** @type {HTMLElement} */ (e.target)).closest('.bps-preset-card'));
        var reset = /** @type {HTMLElement} */ /** @type {HTMLInputElement} */ ((/** @type {HTMLElement} */ (e.target)).closest('#bps-reset-defaults'));

        if (reset) {
            BPS.modal({
                title: i18n.reset_defaults_title || 'Reset to defaults?',
                body: '<p>' + (i18n.reset_defaults_body || 'This wipes your customised settings and re-applies every default. <strong>Your AI keys are not touched.</strong> Continue?') + '</p>',
                okLabel: i18n.reset_defaults_ok || 'Yes, reset',
                cancelLabel: i18n.cancel || 'Cancel',
                onOk: function (close) {
                    reset.disabled = true;
                    BPS.rest('/quick-setup', { method: 'POST', data: { reset: true } }).then(function () {
                        close(true);
                        BPS.toast(i18n.defaults_restored || 'Defaults restored', 'success');
                        setTimeout(function () { window.location.reload(); }, 800);
                    }).catch(function (err) {
                        reset.disabled = false;
                        BPS.toast(err.message || i18n.reset_failed || 'Reset failed', 'error');
                    });
                },
            });
            return;
        }

        if (qs) {
            qs.disabled = true;
            qs.setAttribute('aria-busy', 'true');
            BPS.rest('/quick-setup', { method: 'POST' }).then(function (r) {
                BPS.toast(i18n.setup_complete || 'Setup complete!', 'success');
                BPS.confetti();
                var preview = r.preview || 0;
                var adminBase = (window.bpsCore && window.bpsCore.admin_url ? window.bpsCore.admin_url : '/wp-admin/');
                var dash = adminBase + 'admin.php?page=binaryph-seo';
                var third = r.detected_third_party
                    ? (i18n.third_party_notice || 'We noticed <strong>%s</strong> is active: we will work alongside it.').replace('%s', String(r.detected_third_party)) + ' '
                    : '';
                var keyNote = r.has_provider
                    ? ''
                    : '<p>' + (i18n.one_more_step || '<strong>One more step:</strong> add a free API key so we can generate content.') + ' ' +
                      '<a href="' + r.settings_url + '">' + (i18n.open_ai_providers || 'Open AI & Search →') + '</a></p>';

                // What's already running automatically (no input needed)
                var auto = '<div class="bps-card-meta" style="margin-top:14px">' +
                    '<strong style="color:var(--bps-text)">' + (i18n.already_running || '✓ Already running on best defaults:') + '</strong>' +
                    '<ul style="margin:6px 0 0;padding-left:20px">' +
                    '<li>' + (i18n.auto_sitemap || 'XML sitemap, robots.txt, OpenGraph &amp; Twitter cards') + '</li>' +
                    '<li>' + (i18n.auto_schema || 'Article, Breadcrumb, Organization, FAQ, HowTo, Product, Recipe, Event, Course &amp; Job Posting schema') + '</li>' +
                    '<li>' + (r.has_provider
                        ? (i18n.auto_daily_ai || 'Daily automation (using your AI key)')
                        : (i18n.auto_daily_heuristic || 'Daily automation (heuristic mode now: add a key to upgrade to AI)')) + '</li>' +
                    '<li>' + (i18n.auto_llms || '<code>/llms.txt</code> for AI crawlers · attachment redirects · noindex on date/search archives') + '</li>' +
                    '</ul></div>';

                // Optional inputs the user can fill to unlock more
                var extras = '<details style="margin-top:14px"><summary style="cursor:pointer;color:var(--bps-primary);font-weight:600">' + (i18n.optional_next_steps || 'Optional next steps that need your input') + '</summary>' +
                    '<ul style="margin:8px 0 0;padding-left:20px">' +
                    '<li><a href="' + adminBase + 'admin.php?page=binaryph-seo-settings&tab=tracking">' + (i18n.add_tracking_codes || 'Add Search Console / Bing / GA4 codes') + '</a></li>' +
                    '<li><a href="' + adminBase + 'admin.php?page=binaryph-seo-settings&tab=schema">' + (i18n.add_localbusiness_locations || 'Add LocalBusiness locations') + '</a> ' + (i18n.physical_address_note || '(if you have a physical address)') + '</li>' +
                    '<li><a href="' + adminBase + 'admin.php?page=binaryph-seo-settings&tab=links">' + (i18n.tweak_link_rules || 'Tweak link rules') + '</a> ' + (i18n.link_rules_note || '(nofollow, new-tab, capitalize titles)') + '</li>' +
                    '<li><a href="' + adminBase + 'admin.php?page=binaryph-seo-tools&t=orphans">' + (i18n.find_orphan_pages || 'Find orphan pages') + '</a> ' + (i18n.orphan_pages_note || 'and ask AI for internal-link ideas') + '</li>' +
                    '</ul></details>';

                showResult(
                    '<div class="bps-card">' +
                    '<h2>' + (i18n.all_set || 'You\'re all set 🎉') + '</h2>' +
                    '<p>' + (i18n.applied_defaults || 'We applied the best defaults for your site.') + ' ' + third + '</p>' +
                    '<p>' + (preview > 0
                        ? (i18n.found_items || 'We found <strong>%s</strong> items we can improve.').replace('%s', preview)
                        : (i18n.basics_covered || 'Your content already has the basics covered.')) + '</p>' +
                    keyNote +
                    auto +
                    extras +
                    '<p style="margin-top:18px"><a class="bps-btn bps-btn-primary" href="' + (r.has_provider ? dash : r.settings_url) + '">' + (r.has_provider ? (i18n.go_to_dashboard || 'Go to dashboard') : (i18n.add_api_key || 'Add an API key')) + '</a></p>' +
                    '</div>'
                );
            }).catch(function (e) {
                qs.disabled = false; qs.removeAttribute('aria-busy');
                BPS.toast(e.message || i18n.setup_failed || 'Setup failed', 'error');
            });
        }

        if (preset) {
            var id = preset.dataset.preset;
            preset.disabled = true;
            BPS.rest('/preset', { method: 'POST', data: { id: id } }).then(function (r) {
                if (!r || r.ok !== true) {
                    preset.disabled = false;
                    BPS.toast(i18n.preset_failed || 'Could not apply preset', 'error');
                    return null;
                }
                BPS.toast((i18n.preset_applied || 'Preset applied: %s').replace('%s', preset.querySelector('h3') ? /** @type {HTMLHeadingElement} */ (preset.querySelector('h3')).textContent || '' : String(id)), 'success');
                // Then auto-run quick setup with this preset's overrides already in place.
                return BPS.rest('/quick-setup', { method: 'POST' });
            }).then(function (r) {
                if (!r) return; // Preset failed above - stay on the page.
                window.location.href = (window.bpsCore && window.bpsCore.admin_url ? window.bpsCore.admin_url : '/wp-admin/') + 'admin.php?page=binaryph-seo';
            }).catch(function (e) {
                preset.disabled = false;
                BPS.toast(e.message || i18n.failed || 'Failed', 'error');
            });
        }
    });
})();
