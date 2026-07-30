(function () {
    'use strict';
    if (!window.BPS) return;

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.bps-test-provider');
        if (!btn) return;
        var provider = btn.dataset.provider;
        var orig = btn.textContent;
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        btn.textContent = '…';
        BPS.rest('/test-provider', { method: 'POST', data: { platform: provider } })
            .then(function (r) {
                if (r.ok) {
                    BPS.toast(provider + ': OK in ' + r.ms + 'ms — ' + (r.response || ''), 'success');
                } else {
                    BPS.toast(provider + ': failed (after ' + r.ms + 'ms) — ' + (r.error || 'check the key.'), 'error');
                }
            })
            .catch(function (err) {
                BPS.toast(err.message || 'Test failed', 'error');
            })
            .then(function () {
                btn.disabled = false;
                btn.removeAttribute('aria-busy');
                btn.textContent = orig;
            });
    });

    // ---- AI & Search tab: fetch model lists (free-first, "(free)" labels) ----
    var i18n = (window.bpsCore && window.bpsCore.i18n) || {};
    function t(key, fallback) { return i18n[key] || fallback; }

    function populatePicker(select, rows, current, freeLabel) {
        select.innerHTML = '';
        var placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = t('pick_model', '— pick from the list —');
        select.appendChild(placeholder);
        var freeGroup = document.createElement('optgroup');
        freeGroup.label = t('free_group', 'Free');
        var paidGroup = document.createElement('optgroup');
        paidGroup.label = t('paid_group', 'Paid / metered');
        rows.forEach(function (m) {
            var opt = document.createElement('option');
            opt.value = m.id;
            opt.textContent = m.id === m.label || !m.label ? m.id : m.label + ' — ' + m.id;
            if (m.free) opt.textContent += ' ' + freeLabel;
            if (m.id === current) opt.selected = true;
            (m.free ? freeGroup : paidGroup).appendChild(opt);
        });
        if (freeGroup.children.length) select.appendChild(freeGroup);
        if (paidGroup.children.length) select.appendChild(paidGroup);
        select.hidden = false;
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.bps-fetch-models');
        if (!btn) return;
        var provider = btn.dataset.provider;
        var input = document.getElementById(btn.dataset.target);
        var select = document.querySelector('.bps-model-select[data-target="' + btn.dataset.target + '"]');
        if (!provider || !select) return;
        var orig = btn.textContent;
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        btn.textContent = '…';
        BPS.rest('/providers/' + provider + '/models', { method: 'GET' })
            .then(function (r) {
                if (!r.ok || !r.models || !r.models.length) {
                    BPS.toast(t('no_models', 'No models returned — check the API key.'), 'error');
                    return;
                }
                populatePicker(select, r.models, (input && input.value) || r.current || '', t('free_suffix', '(free)'));
                BPS.toast(r.models.length + ' ' + t('models_loaded', 'models loaded — free ones first.'), 'success');
            })
            .catch(function (err) { BPS.toast(err.message || t('fetch_failed', 'Fetch failed'), 'error'); })
            .then(function () {
                btn.disabled = false;
                btn.removeAttribute('aria-busy');
                btn.textContent = orig;
            });
    });

    // Picking from a fetched list writes into the text input — the input stays the
    // saved field, so manual model ids keep working.
    document.addEventListener('change', function (e) {
        if (!e.target.classList || !e.target.classList.contains('bps-model-select')) return;
        var input = document.getElementById(e.target.dataset.target);
        if (input && e.target.value) input.value = e.target.value;
    });

    // ---- Fetch the user's Mistral agents for the search-agent picker ----
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.bps-fetch-agents');
        if (!btn) return;
        var input = document.getElementById(btn.dataset.target);
        var select = document.querySelector('.bps-model-select[data-target="' + btn.dataset.target + '"]');
        if (!select) return;
        var orig = btn.textContent;
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        btn.textContent = '…';
        BPS.rest('/providers/mistral/agents', { method: 'GET' })
            .then(function (r) {
                if (!r.ok || !r.agents || !r.agents.length) {
                    BPS.toast(t('no_agents', 'No agents found on this Mistral account.'), 'error');
                    return;
                }
                var rows = r.agents.map(function (a) {
                    return { id: a.id, label: a.name + (a.model ? ' (' + a.model + ')' : ''), free: false };
                });
                populatePicker(select, rows, (input && input.value) || r.current || '', '');
                BPS.toast(r.agents.length + ' ' + t('agents_loaded', 'agents loaded.'), 'success');
            })
            .catch(function (err) { BPS.toast(err.message || t('fetch_failed', 'Fetch failed'), 'error'); })
            .then(function () {
                btn.disabled = false;
                btn.removeAttribute('aria-busy');
                btn.textContent = orig;
            });
    });

    // ---- Test a search engine ----
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.bps-test-search');
        if (!btn) return;
        var engine = btn.dataset.engine;
        var orig = btn.textContent;
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        btn.textContent = '…';
        BPS.rest('/search/test', { method: 'POST', data: { engine: engine } })
            .then(function (r) {
                if (r.ok) {
                    BPS.toast(engine + ': ' + r.count + ' ' + t('results_in', 'results in') + ' ' + r.ms + 'ms' + (r.first ? ' — ' + r.first : ''), 'success');
                } else {
                    BPS.toast(engine + ': ' + (r.error || t('test_failed', 'test failed')), 'error');
                }
            })
            .catch(function (err) { BPS.toast(err.message || t('test_failed', 'Test failed'), 'error'); })
            .then(function () {
                btn.disabled = false;
                btn.removeAttribute('aria-busy');
                btn.textContent = orig;
            });
    });

    // ---- Reorder provider / engine cards (buttons, not drag — works on touch) ----
    function syncOrder(stack) {
        var isEngines = stack.id === 'bps-engine-stack';
        var hidden = document.getElementById(isEngines ? 'bps_lb_search_order' : 'bps_lb_ai_order');
        if (!hidden) return;
        var ids = [];
        stack.querySelectorAll('.bps-provider-card').forEach(function (card) {
            ids.push(card.dataset.provider || card.dataset.engine);
        });
        hidden.value = ids.join(',');
    }

    document.addEventListener('click', function (e) {
        var up = e.target.closest('.bps-order-up');
        var down = e.target.closest('.bps-order-down');
        if (!up && !down) return;
        var card = e.target.closest('.bps-provider-card');
        var stack = e.target.closest('.bps-provider-stack');
        if (!card || !stack) return;
        if (up && card.previousElementSibling) {
            stack.insertBefore(card, card.previousElementSibling);
        } else if (down && card.nextElementSibling) {
            stack.insertBefore(card.nextElementSibling, card);
        }
        syncOrder(stack);
        // Keep the button under the finger/cursor focused after the move.
        (up || down).focus();
    });

    // ---- Verification meta-tag auto-strip ----
    document.addEventListener('blur', function (e) {
        if (!e.target || !e.target.matches || !e.target.matches('[data-bps-verify-input]')) return;
        var v = e.target.value || '';
        var m = v.match(/content=["']([^"']+)["']/i);
        if (m) e.target.value = m[1];
    }, true);

    // ---- LocalBusiness location editor ----
    function locTemplate() {
        var html = ''
            + '<div class="bps-repeater-row" data-location-row>'
            +   '<button type="button" class="bps-repeater-remove" aria-label="Remove location">×</button>'
            +   '<div class="bps-grid-fields">'
            +     '<label>Name<input type="text" data-loc-field="name"></label>'
            +     '<label>Type<select data-loc-field="type">'
            +       ['LocalBusiness','Restaurant','Store','Hotel','MedicalBusiness','AutomotiveBusiness','HealthAndBeautyBusiness','HomeAndConstructionBusiness','LegalService','Plumber','RealEstateAgent','TravelAgency'].map(function(t){return '<option value="'+t+'">'+t+'</option>';}).join('')
            +     '</select></label>'
            +     '<label>URL<input type="url" data-loc-field="url" placeholder="https://..."></label>'
            +     '<label>Phone<input type="text" data-loc-field="phone"></label>'
            +     '<label>Price range<input type="text" data-loc-field="priceRange" placeholder="$$"></label>'
            +     '<label>Image URL<input type="url" data-loc-field="image"></label>'
            +     '<label>Street address<input type="text" data-addr-field="streetAddress"></label>'
            +     '<label>City<input type="text" data-addr-field="city"></label>'
            +     '<label>Region / State<input type="text" data-addr-field="region"></label>'
            +     '<label>Postal code<input type="text" data-addr-field="postalCode"></label>'
            +     '<label>Country<input type="text" data-addr-field="country" placeholder="US"></label>'
            +     '<label>Latitude / Longitude<span style="display:flex;gap:6px"><input type="text" data-geo-field="lat" placeholder="lat" style="flex:1"><input type="text" data-geo-field="lng" placeholder="lng" style="flex:1"></span></label>'
            +   '</div>'
            + '</div>';
        return html;
    }

    document.addEventListener('click', function (e) {
        if (e.target.id === 'bps-locations-add') {
            var list = document.getElementById('bps-locations-list');
            if (!list) return;
            var wrap = document.createElement('div');
            wrap.innerHTML = locTemplate();
            list.appendChild(wrap.firstChild);
        }
        if (e.target.classList && e.target.classList.contains('bps-repeater-remove')) {
            var row = e.target.closest('[data-location-row]');
            if (!row) return;
            var list = document.getElementById('bps-locations-list');
            row.remove();
            if (list && !list.querySelector('[data-location-row]')) {
                // Always keep at least one empty row visible
                var w = document.createElement('div');
                w.innerHTML = locTemplate();
                list.appendChild(w.firstChild);
            }
        }
    });

    // Serialize locations into the hidden input on form submit. Only fires on the
    // BinaryPH settings form (which contains the hidden field), so other forms on the
    // admin page are untouched.
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.matches || !form.matches('form')) return;
        var hidden = form.querySelector('#bps_schema_localbusiness_locations');
        if (!hidden) return; // Not our form — ignore.
        var rows = form.querySelectorAll('[data-location-row]');
        var out = [];
        rows.forEach(function (row) {
            var loc = {};
            row.querySelectorAll('[data-loc-field]').forEach(function (el) {
                var v = (el.value || '').trim();
                if (v) loc[el.dataset.locField] = v;
            });
            var addr = {};
            row.querySelectorAll('[data-addr-field]').forEach(function (el) {
                var v = (el.value || '').trim();
                if (v) addr[el.dataset.addrField] = v;
            });
            if (Object.keys(addr).length) loc.address = addr;
            var geo = {};
            row.querySelectorAll('[data-geo-field]').forEach(function (el) {
                var v = (el.value || '').trim();
                if (v) geo[el.dataset.geoField] = v;
            });
            if (Object.keys(geo).length) loc.geo = geo;
            if (loc.name) out.push(loc);
        });
        hidden.value = out.length ? JSON.stringify(out) : '';
    });
})();
