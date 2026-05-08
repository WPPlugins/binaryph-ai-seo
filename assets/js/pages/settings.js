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
                    BPS.toast(provider + ': failed (after ' + r.ms + 'ms). Check the key.', 'error');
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
