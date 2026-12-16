(function () {
    'use strict';

    var node = document.getElementById('analytics');
    if (!node) {
        return;
    }

    var items;
    try {
        items = JSON.parse(node.getAttribute('data-analytics') || '[]');
    } catch (e) {
        return;
    }

    if (!Array.isArray(items)) {
        return;
    }

    var loaded = false;
    var blocked = false;

    function consentAllowed() {
        // Без баннера согласия (настройка выключена) счётчики грузятся как раньше.
        if (!document.getElementById('consent-config')) {
            return true;
        }
        return !!(window.MtsConsent && typeof window.MtsConsent.has === 'function'
            && window.MtsConsent.has('analytics'));
    }

    function load(src, callback) {
        var script = document.createElement('script');
        script.async = true;
        script.src = src;
        if (callback) {
            script.addEventListener('load', callback);
        }
        document.head.appendChild(script);
    }

    function initMetrika(item) {
        window.ym = window.ym || function () {
            (window.ym.a = window.ym.a || []).push(arguments);
        };
        window.ym.l = Date.now();

        load(item.src, function () {
            window.ym(Number(item.id), 'init', {
                clickmap: true,
                trackLinks: true,
                accurateTrackBounce: true
            });
        });
    }

    function initGoogle(item) {
        window.dataLayer = window.dataLayer || [];
        window.gtag = window.gtag || function () {
            window.dataLayer.push(arguments);
        };

        window.gtag('js', new Date());
        window.gtag('config', item.id);
        load(item.src);
    }

    function initAll() {
        if (loaded || blocked) {
            return;
        }
        loaded = true;

        items.forEach(function (item) {
            if (!item || !item.provider || !item.id || !item.src) {
                return;
            }

            if (item.provider === 'metrika') {
                initMetrika(item);
            } else if (item.provider === 'google') {
                initGoogle(item);
            }
        });
    }

    function disableGoogle() {
        items.forEach(function (item) {
            if (item && item.provider === 'google' && item.id) {
                window['ga-disable-' + item.id] = true;
            }
        });
    }

    window.addEventListener('consent:change', function (event) {
        var analytics = !!(event && event.detail && event.detail.analytics);
        if (analytics) {
            blocked = false;
            initAll();
        } else {
            blocked = true;
            disableGoogle();
        }
    });

    function start() {
        if (consentAllowed()) {
            initAll();
        } else {
            disableGoogle();
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
