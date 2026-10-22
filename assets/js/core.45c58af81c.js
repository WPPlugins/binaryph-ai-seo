/* BinaryPH AI SEO - core admin JS. Vanilla, no dependencies (jQuery + wp-api-fetch loaded separately). */
(function (root) {
    'use strict';
    var i18n = (window.bpsCore && window.bpsCore.i18n) || {};

    // ---------- Toast host ----------
    function ensureToastHost() {
        var host = document.querySelector('.bps-toast-host');
        if (!host) {
            host = document.createElement('div');
            host.className = 'bps-toast-host';
            host.setAttribute('aria-live', 'polite');
            host.setAttribute('aria-atomic', 'false');
            document.body.appendChild(host);
        }
        return host;
    }

    /**
     * @param {string} msg
     * @param {string} [type]
     * @param {number | null} [ms]
     */
    function toast(msg, type, ms) {
        type = type || 'info';
        ms = ms == null ? 4000 : ms;
        var host = ensureToastHost();
        var el = document.createElement('div');
        el.className = 'bps-toast';
        el.dataset.type = type;
        el.setAttribute('role', type === 'error' ? 'alert' : 'status');
        el.innerHTML = '<span class="bps-toast-msg"></span><button class="bps-toast-close">&times;</button>';
        /** @type {HTMLElement} */ (el.querySelector('.bps-toast-close')).setAttribute('aria-label', i18n.close || 'Close');
        /** @type {HTMLElement} */ (el.querySelector('.bps-toast-msg')).textContent = msg;
        var closer = function () { if (el.parentNode) el.parentNode.removeChild(el); };
        /** @type {HTMLElement} */ (el.querySelector('.bps-toast-close')).addEventListener('click', closer);
        host.appendChild(el);
        if (ms > 0) setTimeout(closer, ms);
        return el;
    }

    // ---------- Confetti ----------
    /**
     * @param {number} [durationMs]
     */
    function confetti(durationMs) {
        var host = document.createElement('div');
        host.className = 'bps-confetti';
        var colors = ['#2271b1','#7c3aed','#00a32a','#dba617','#d63638','#72aee6'];
        for (var i = 0; i < 80; i++) {
            var s = document.createElement('span');
            s.style.left = (Math.random() * 100) + '%';
            s.style.top = '-10px';
            s.style.background = colors[i % colors.length];
            s.style.setProperty('--bps-x', ((Math.random()-0.5)*200) + 'px');
            s.style.animationDelay = (Math.random()*0.4) + 's';
            host.appendChild(s);
        }
        document.body.appendChild(host);
        setTimeout(function(){ if (host.parentNode) host.parentNode.removeChild(host); }, durationMs || 1800);
    }

    // ---------- Modal ----------
    var modalCounter = 0;
    /**
     * @param {BpsModalOptions} opts
     */
    function modal(opts) {
        opts = opts || {};
        var lastFocus = /** @type {HTMLElement} */ (document.activeElement);
        var titleId = 'bps-modal-title-' + (++modalCounter);
        var bd = document.createElement('div');
        bd.className = 'bps-modal-backdrop';
        bd.innerHTML = '<div class="bps-modal" role="dialog" aria-modal="true" aria-labelledby="' + titleId + '">' +
            '<h2 id="' + titleId + '"></h2><div class="bps-modal-body"></div>' +
            '<div class="bps-modal-actions">' +
            (opts.cancel !== false ? '<button class="bps-btn bps-modal-cancel" type="button"></button>' : '') +
            '<button class="bps-btn bps-btn-primary bps-modal-ok" type="button"></button>' +
            '</div></div>';
        var dialog = /** @type {HTMLElement} */ (bd.querySelector('[role="dialog"]'));
        /** @type {HTMLHeadingElement} */ (bd.querySelector('h2')).textContent = opts.title || '';
        var body = /** @type {HTMLElement} */ (bd.querySelector('.bps-modal-body'));
        if (typeof opts.body === 'string') body.innerHTML = opts.body;
        else if (opts.body instanceof Node) body.appendChild(opts.body);
        if (opts.cancel !== false) /** @type {HTMLElement} */ (bd.querySelector('.bps-modal-cancel')).textContent = opts.cancelLabel || (i18n.cancel || 'Cancel');
        /** @type {HTMLElement} */ (bd.querySelector('.bps-modal-ok')).textContent = opts.okLabel || (i18n.ok || 'OK');

        function getFocusables() {
            var nodes = dialog.querySelectorAll('button, input, select, textarea, a[href], [tabindex]:not([tabindex="-1"])');
            return Array.prototype.filter.call(nodes, function (n) {
                return !n.disabled && n.offsetParent !== null;
            });
        }
        /**
         * @param {unknown} [result]
         */
        function close(result) {
            document.body.removeChild(bd);
            document.removeEventListener('keydown', onKey);
            if (lastFocus && lastFocus.focus) lastFocus.focus();
            if (opts.onClose) opts.onClose(result);
        }
        /**
         * @param {KeyboardEvent} e
         */
        function onKey(e) {
            if (e.key === 'Escape') { e.preventDefault(); close(false); return; }
            if (e.key === 'Tab') {
                var focusables = getFocusables();
                if (!focusables.length) { e.preventDefault(); return; }
                var first = focusables[0];
                var last = focusables[focusables.length - 1];
                if (e.shiftKey && document.activeElement === first) {
                    e.preventDefault();
                    last.focus();
                } else if (!e.shiftKey && document.activeElement === last) {
                    e.preventDefault();
                    first.focus();
                }
            }
        }
        document.addEventListener('keydown', onKey);
        if (opts.cancel !== false) /** @type {HTMLElement} */ (bd.querySelector('.bps-modal-cancel')).addEventListener('click', function(){ close(false); });
        /** @type {HTMLElement} */ (bd.querySelector('.bps-modal-ok')).addEventListener('click', function(){ if (opts.onOk) opts.onOk(close); else close(true); });

        document.body.appendChild(bd);
        // Focus first action
        var focusables = bd.querySelectorAll('button, input, select, textarea, [tabindex]:not([tabindex="-1"])');
        if (focusables.length) /** @type {HTMLElement} */ (focusables[0]).focus();
        return { el: bd, close: close };
    }

    // ---------- REST fetch ----------
    /**
     * @param {string} path
     * @param {BpsRestOptions} [opts]
     */
    function rest(path, opts) {
        opts = opts || {};
        if (typeof wp !== 'undefined' && wp.apiFetch) {
            return wp.apiFetch({ path: 'bps/v1' + path, method: opts.method || 'GET', data: opts.data });
        }
        var url = (window.bpsCore && window.bpsCore.rest_url ? window.bpsCore.rest_url : '/wp-json/bps/v1/') + path.replace(/^\//, '');
        /** @type {RequestInit} */
        var init = {
            method: opts.method || 'GET',
            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': /** @type {string} */ (/** @type {BpsCoreData} */ (window.bpsCore).nonce) },
            credentials: 'same-origin',
        };
        if (opts.data) init.body = JSON.stringify(opts.data);
        return fetch(url, init).then(function (r) {
            if (!r.ok) {
                return r.json().then(function (j) {
                    var e = /** @type {Error & { code?: string, data?: unknown }} */ (new Error(j.message || ('HTTP ' + r.status)));
                    if (j.code) e.code = j.code;
                    if (j.data) e.data = j.data;
                    throw e;
                });
            }
            return r.json();
        });
    }

    /**
     * @param {any} err
     * @returns {never}
     */
    function restCatch(err) {
        toast((err && err.message) || i18n.generic_error || 'Error', 'error');
        throw err;
    }

    // ---------- Score ring ----------
    /**
     * @param {Element} el
     * @param {number} score
     * @param {{ size?: number, stroke?: number }} [opts]
     */
    function renderScoreRing(el, score, opts) {
        opts = opts || {};
        var size = opts.size || 140, stroke = opts.stroke || 12, r = (size - stroke) / 2;
        var c = 2 * Math.PI * r;
        var pct = Math.max(0, Math.min(100, score|0));
        var off = c * (1 - pct/100);
        var color = pct >= 80 ? 'var(--bps-success)' : (pct >= 60 ? 'var(--bps-warning)' : 'var(--bps-error)');
        el.innerHTML =
          '<div class="bps-score-ring" style="width:'+size+'px;height:'+size+'px">' +
            '<svg width="'+size+'" height="'+size+'">' +
              '<circle cx="'+size/2+'" cy="'+size/2+'" r="'+r+'" stroke="var(--bps-border)" stroke-width="'+stroke+'" fill="none"/>' +
              '<circle cx="'+size/2+'" cy="'+size/2+'" r="'+r+'" stroke="'+color+'" stroke-width="'+stroke+'" fill="none" stroke-linecap="round" stroke-dasharray="'+c.toFixed(2)+'" stroke-dashoffset="'+off.toFixed(2)+'"/>' +
            '</svg>' +
            '<div class="bps-score-text">'+pct+'<span class="bps-score-suffix">/100</span></div>' +
          '</div>';
    }

    // ---------- Char counter ----------
    /**
     * @param {HTMLInputElement | HTMLTextAreaElement} input
     * @param {HTMLElement} target
     * @param {number} min
     * @param {number} max
     */
    function bindCounter(input, target, min, max) {
        function update() {
            var len = (input.value || '').length;
            target.textContent = len + '/' + max;
            target.dataset.state = len === 0 ? 'warn' : (len < min ? 'warn' : (len > max ? 'bad' : 'ok'));
        }
        input.addEventListener('input', update);
        update();
    }

    // ---------- Secret fields (API keys): show while pressed, hidden on every load ----------
    document.addEventListener('click', function (e) {
        var btn = /** @type {HTMLElement | null} */ (/** @type {HTMLElement} */ (e.target).closest('.bps-secret-toggle'));
        if (!btn) return;
        var input = /** @type {HTMLInputElement | null} */ (document.getElementById(btn.getAttribute('aria-controls') || ''));
        if (!input) return;
        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        btn.setAttribute('aria-pressed', show ? 'true' : 'false');
        btn.setAttribute('aria-label', (show ? btn.dataset.labelHide : btn.dataset.labelShow) || '');
        var icon = btn.querySelector('.dashicons');
        if (icon) {
            icon.classList.toggle('dashicons-visibility', !show);
            icon.classList.toggle('dashicons-hidden', show);
        }
    });

    // ---------- Help-card dismiss ----------
    document.addEventListener('click', function (e) {
        var btn = /** @type {HTMLElement} */ (e.target).closest('.bps-help-card .bps-dismiss');
        if (!btn) return;
        var card = /** @type {HTMLElement} */ (btn.closest('.bps-help-card'));
        var page = card && card.dataset.page;
        if (card) card.hidden = true;
        if (page) rest('/dismiss-help', { method: 'POST', data: { page: page } }).catch(function(){});
    });

    // ---------- Public API ----------
    root.BPS = {
        toast: toast,
        modal: modal,
        rest: rest,
        restCatch: restCatch,
        confetti: confetti,
        renderScoreRing: renderScoreRing,
        bindCounter: bindCounter,
    };
})(window);
