/*
 * Единый helper CSP-nonce для сторонних библиотек (EditorJS и др.).
 *
 * Библиотеки вставляют собственные <style>/<script> через document.createElement
 * без nonce, и строгий style-src их блокирует. Скрипт читает nonce страницы из
 * meta[name="csp-nonce"] (или [data-csp-nonce]), один раз подменяет
 * createElement/createElementNS и проставляет nonce новым style/script.
 *
 * Использование:
 *   CspNonce.get()         — nonce текущей страницы (строка)
 *   CspNonce.install()     — принудительно включить подстановку (идемпотентно)
 *   CspNonce.styleConfig() — { nonce: '...' } для EditorJS style-конфига
 */
(function (window, document) {
    'use strict';

    if (window.CspNonce && window.CspNonce.__helper) {
        return;
    }

    var nonce = '';
    var installed = false;

    function readNonce() {
        var meta = document.querySelector('meta[name="csp-nonce"]');
        if (meta && meta.content) {
            return String(meta.content);
        }

        var holder = document.querySelector('[data-csp-nonce]');
        if (holder && holder.dataset && holder.dataset.cspNonce) {
            return String(holder.dataset.cspNonce);
        }

        return '';
    }

    function applyNonce(element, tagName) {
        var tag = String(tagName || (element && element.tagName) || '').toLowerCase();
        if (!nonce || !element || (tag !== 'style' && tag !== 'script')) {
            return element;
        }

        element.setAttribute('nonce', nonce);
        return element;
    }

    function install(value) {
        nonce = value ? String(value) : (nonce || readNonce());
        if (!nonce || installed) {
            return false;
        }
        installed = true;

        var nativeCreateElement = document.createElement.bind(document);
        document.createElement = function (tagName, options) {
            return applyNonce(nativeCreateElement(tagName, options), tagName);
        };

        if (typeof document.createElementNS === 'function') {
            var nativeCreateElementNS = document.createElementNS.bind(document);
            document.createElementNS = function (namespace, qualifiedName, options) {
                var tag = String(qualifiedName).split(':').pop();
                return applyNonce(nativeCreateElementNS(namespace, qualifiedName, options), tag);
            };
        }

        return true;
    }

    function get() {
        nonce = nonce || readNonce();
        return nonce;
    }

    function styleConfig() {
        var value = get();
        return value ? { nonce: value } : undefined;
    }

    window.CspNonce = {
        __helper: true,
        get: get,
        install: install,
        styleConfig: styleConfig
    };

    if (readNonce()) {
        install();
    } else {
        document.addEventListener('DOMContentLoaded', function () {
            if (readNonce()) {
                install();
            }
        }, { once: true });
    }
})(window, document);
