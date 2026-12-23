/* Подсветка кода (highlight.js) и кнопка «Скопировать» в блоках кода статей. */
(function () {
    'use strict';

    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }

        return new Promise(function (resolve, reject) {
            var area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.top = '-1000px';
            document.body.appendChild(area);
            area.select();

            try {
                var ok = document.execCommand('copy');
                document.body.removeChild(area);
                if (ok) {
                    resolve();
                } else {
                    reject(new Error('copy_failed'));
                }
            } catch (error) {
                document.body.removeChild(area);
                reject(error);
            }
        });
    }

    function highlightCode() {
        if (typeof window.hljs === 'undefined') {
            return;
        }

        var nodes = document.querySelectorAll('.code-block pre code');
        for (var i = 0; i < nodes.length; i++) {
            if (nodes[i].dataset && nodes[i].dataset.highlighted === 'yes') {
                continue;
            }
            try {
                window.hljs.highlightElement(nodes[i]);
            } catch (error) {
                /* Подсветка не должна ломать страницу. */
            }
        }
    }

    function showCopied(button) {
        var original = button.getAttribute('data-label') || button.textContent;
        var copied = button.getAttribute('data-copied-label') || original;

        button.textContent = copied;
        button.classList.add('is-copied');
        clearTimeout(button._codeBlockTimer);
        button._codeBlockTimer = setTimeout(function () {
            button.textContent = original;
            button.classList.remove('is-copied');
        }, 1600);
    }

    function initCopy() {
        document.addEventListener('click', function (event) {
            var target = event.target;
            while (target && target !== document && !(target.hasAttribute && target.hasAttribute('data-code-copy'))) {
                target = target.parentElement;
            }

            if (!target || !target.hasAttribute || !target.hasAttribute('data-code-copy')) {
                return;
            }

            var block = target.closest ? target.closest('.code-block') : null;
            var code = block ? block.querySelector('pre code') : null;
            if (!code) {
                return;
            }

            event.preventDefault();
            copyText(String(code.innerText || code.textContent || '').replace(/\n$/, ''))
                .then(function () {
                    showCopied(target);
                })
                .catch(function () {
                    /* Буфер обмена недоступен — молча пропускаем. */
                });
        });
    }

    function init() {
        highlightCode();
        initCopy();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
