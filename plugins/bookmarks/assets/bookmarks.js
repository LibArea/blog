/* Плагин «Закладки»: переключение закладки без перезагрузки страницы.
   Если AJAX не сработал, форма отправляется обычным способом. */
(function () {
    'use strict';

    function applyState(form, bookmarked) {
        form.classList.toggle('is-bookmarked', bookmarked);
        var button = form.querySelector('.plugin-bookmark__btn');
        if (!button) {
            return;
        }
        button.classList.toggle('is-active', bookmarked);
        button.setAttribute('aria-pressed', bookmarked ? 'true' : 'false');

        var label = bookmarked ? form.getAttribute('data-label-saved') : form.getAttribute('data-label-add');
        var hint = bookmarked ? form.getAttribute('data-title-saved') : form.getAttribute('data-title-add');
        var text = button.querySelector('.plugin-bookmark__label');
        if (text && label) {
            text.textContent = label;
        }
        if (hint) {
            button.setAttribute('title', hint);
            button.setAttribute('aria-label', hint);
        }
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || !form.matches || !form.matches('form[data-bookmark-form]')) {
            return;
        }
        if (typeof fetch !== 'function') {
            return;
        }

        event.preventDefault();
        var button = form.querySelector('.plugin-bookmark__btn');
        if (button) {
            button.disabled = true;
        }

        fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        }).then(function (response) {
            var type = response.headers.get('content-type') || '';
            if (!response.ok || type.indexOf('application/json') === -1) {
                throw new Error('HTTP ' + response.status);
            }
            return response.json();
        }).then(function (data) {
            if (button) {
                button.disabled = false;
            }
            if (data && data.ok) {
                applyState(form, !!data.bookmarked);
                return;
            }
            throw new Error('Bad response');
        }).catch(function () {
            if (button) {
                button.disabled = false;
            }
            form.submit();
        });
    });
})();
