/*
 * Подтверждение действий без inline-обработчиков.
 *
 * CSP запрещает атрибуты вида onsubmit="return confirm(...)", поэтому формы
 * и кнопки помечаются data-confirm="текст", а диалог показывает этот скрипт.
 */
(function () {
    'use strict';

    function confirmAction(element) {
        var text = element.getAttribute('data-confirm') || '';
        if (text === '') {
            return true;
        }

        return window.confirm(text);
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || form.tagName !== 'FORM') {
            return;
        }
        if (!confirmAction(form)) {
            event.preventDefault();
        }
    }, true);

    document.addEventListener('click', function (event) {
        var target = event.target;
        var element = target && target.closest ? target.closest('[data-confirm]') : null;
        if (!element || element.tagName === 'FORM') {
            return;
        }
        if (!confirmAction(element)) {
            event.preventDefault();
            event.stopPropagation();
        }
    }, true);
})();
