/* Реакции: переключение без перезагрузки. */
(function () {
    'use strict';

    function csrfToken() {
        var match = document.cookie.match(/(?:^|;\s*)__Host-mts_csrf=([^;]+)/) ||
            document.cookie.match(/(?:^|;\s*)mts_csrf=([^;]+)/);
        if (match) {
            return decodeURIComponent(match[1]);
        }
        var field = document.querySelector('input[name="csrf"]');
        return field ? field.value : '';
    }

    function apply(box, data) {
        box.querySelectorAll('[data-reaction-kind]').forEach(function (button) {
            var kind = button.dataset.reactionKind;
            var count = button.querySelector('.m-reaction-count');
            if (count && data.counts && typeof data.counts[kind] !== 'undefined') {
                count.textContent = String(data.counts[kind]);
            }
            // Активна только одна реакция посетителя: при смене эмодзи
            // прежняя кнопка обязательно сбрасывается.
            var active = !!data.active && kind === data.kind;
            button.classList.toggle('is-active', active);
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-reaction-kind]');
        if (!button) {
            return;
        }

        var box = button.closest('[data-reaction-box]');
        if (!box) {
            return;
        }

        event.preventDefault();

        var body = new FormData();
        body.append('type', button.dataset.reactionType || 'post');
        body.append('target_id', button.dataset.reactionId || '');
        body.append('kind', button.dataset.reactionKind || 'like');

        fetch('/reactions/toggle', {
            method: 'POST',
            headers: { 'X-CSRF-Token': csrfToken() },
            body: body,
            credentials: 'same-origin'
        }).then(function (response) {
            return response.json();
        }).then(function (data) {
            if (data && data.ok) {
                apply(box, data);
            }
        }).catch(function () {
            /* сеть недоступна — оставляем как было */
        });
    });
})();
