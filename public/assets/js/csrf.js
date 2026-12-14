/* Подставляет CSRF-токен из cookie в формы на кэшированной странице. */
(function () {
    'use strict';

    function readCookie(name) {
        var match = document.cookie.match('(^|;)\\s*' + name + '\\s*=\\s*([^;]+)');
        return match ? decodeURIComponent(match[2]) : '';
    }

    function fill() {
        var token = readCookie('__Host-mts_csrf') || readCookie('mts_csrf');
        if (!token) {
            return;
        }
        var fields = document.querySelectorAll('input[data-csrf="cookie"]');
        for (var i = 0; i < fields.length; i++) {
            fields[i].value = token;
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', fill);
    } else {
        fill();
    }
})();
