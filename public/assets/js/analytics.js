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
})();
