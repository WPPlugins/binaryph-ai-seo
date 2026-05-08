(function () {
    'use strict';
    if (!window.BPS) return;

    function showResult(html) {
        var el = document.getElementById('bps-wizard-result');
        if (!el) return;
        el.hidden = false;
        el.innerHTML = html;
    }

    document.addEventListener('click', function (e) {
        var qs = e.target.closest('#bps-quick-setup');
        var preset = e.target.closest('.bps-preset-card');
        var reset = e.target.closest('#bps-reset-defaults');

        if (reset) {
            BPS.modal({
                title: 'Reset to defaults?',
                body: '<p>This wipes your customised settings and re-applies every default. <strong>Your AI keys are not touched.</strong></p><p>Continue?</p>',
                okLabel: 'Yes, reset',
                cancelLabel: 'Cancel',
                onOk: function (close) {
                    reset.disabled = true;
                    BPS.rest('/quick-setup', { method: 'POST', data: { reset: true } }).then(function () {
                        close(true);
                        BPS.toast('Defaults restored', 'success');
                        setTimeout(function () { window.location.reload(); }, 800);
                    }).catch(function (err) {
                        reset.disabled = false;
                        BPS.toast(err.message || 'Reset failed', 'error');
                    });
                },
            });
            return;
        }

        if (qs) {
            qs.disabled = true;
            qs.setAttribute('aria-busy', 'true');
            BPS.rest('/quick-setup', { method: 'POST' }).then(function (r) {
                BPS.toast('Setup complete!', 'success');
                BPS.confetti();
                var preview = r.preview || 0;
                var adminBase = (window.bpsCore && window.bpsCore.admin_url ? window.bpsCore.admin_url : '/wp-admin/');
                var dash = adminBase + 'admin.php?page=binaryph-seo';
                var third = r.detected_third_party
                    ? 'We noticed <strong>' + r.detected_third_party + '</strong> is active — we will work alongside it. '
                    : '';
                var keyNote = r.has_provider
                    ? ''
                    : '<p><strong>One more step:</strong> add a free API key so we can generate content. ' +
                      '<a href="' + r.settings_url + '">Open AI Providers →</a></p>';

                // What's already running automatically (no input needed)
                var auto = '<div class="bps-card-meta" style="margin-top:14px">' +
                    '<strong style="color:var(--bps-text)">✓ Already running on best defaults:</strong>' +
                    '<ul style="margin:6px 0 0;padding-left:20px">' +
                    '<li>XML sitemap, robots.txt, OpenGraph &amp; Twitter cards</li>' +
                    '<li>Article, Breadcrumb, Organization, FAQ, HowTo, Product, Recipe, Event, Course &amp; Job Posting schema</li>' +
                    '<li>Daily automation (' + (r.has_provider ? 'using your AI key' : 'will start once you add a key') + ')</li>' +
                    '<li><code>/llms.txt</code> for AI crawlers · attachment redirects · noindex on date/search archives</li>' +
                    '</ul></div>';

                // Optional inputs the user can fill to unlock more
                var extras = '<details style="margin-top:14px"><summary style="cursor:pointer;color:var(--bps-primary);font-weight:600">Optional next steps that need your input</summary>' +
                    '<ul style="margin:8px 0 0;padding-left:20px">' +
                    '<li><a href="' + adminBase + 'admin.php?page=binaryph-seo-settings&tab=tracking">Add Search Console / Bing / GA4 codes</a></li>' +
                    '<li><a href="' + adminBase + 'admin.php?page=binaryph-seo-settings&tab=schema">Add LocalBusiness locations</a> (if you have a physical address)</li>' +
                    '<li><a href="' + adminBase + 'admin.php?page=binaryph-seo-settings&tab=links">Tweak link rules</a> (nofollow, new-tab, capitalize titles)</li>' +
                    '<li><a href="' + adminBase + 'admin.php?page=binaryph-seo-tools&t=orphans">Find orphan pages</a> and ask AI for internal-link ideas</li>' +
                    '</ul></details>';

                showResult(
                    '<div class="bps-card">' +
                    '<h2>You\'re all set 🎉</h2>' +
                    '<p>We applied the best defaults for your site. ' + third + '</p>' +
                    '<p>' + (preview > 0 ? 'We found <strong>' + preview + '</strong> items we can improve.' : 'Your content already has the basics covered.') + '</p>' +
                    keyNote +
                    auto +
                    extras +
                    '<p style="margin-top:18px"><a class="bps-btn bps-btn-primary" href="' + (r.has_provider ? dash : r.settings_url) + '">' + (r.has_provider ? 'Go to dashboard' : 'Add an API key') + '</a></p>' +
                    '</div>'
                );
                if (r.has_provider) setTimeout(function () { window.location.href = dash; }, 4000);
            }).catch(function (e) {
                qs.disabled = false; qs.removeAttribute('aria-busy');
                BPS.toast(e.message || 'Setup failed', 'error');
            });
        }

        if (preset) {
            var id = preset.dataset.preset;
            preset.disabled = true;
            BPS.rest('/preset', { method: 'POST', data: { id: id } }).then(function () {
                BPS.toast('Preset applied: ' + (preset.querySelector('h3') ? preset.querySelector('h3').textContent : id), 'success');
                // Then auto-run quick setup with this preset's overrides already in place.
                return BPS.rest('/quick-setup', { method: 'POST' });
            }).then(function () {
                window.location.href = (window.bpsCore && window.bpsCore.admin_url ? window.bpsCore.admin_url : '/wp-admin/') + 'admin.php?page=binaryph-seo';
            }).catch(function (e) {
                preset.disabled = false;
                BPS.toast(e.message || 'Failed', 'error');
            });
        }
    });
})();
