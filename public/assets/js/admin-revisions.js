/* Предпросмотр версии записи: HTML приходит с сервера, в пост ничего не пишется. */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var modalEl = document.getElementById('revision-preview');
        var body = document.getElementById('revision-preview-body');
        var title = document.getElementById('revision-preview-title');

        if (!modalEl || !body || typeof bootstrap === 'undefined') {
            return;
        }

        var defaultTitle = title ? title.textContent : '';
        var modal = null;
        var request = 0;

        function show() {
            modal = modal || new bootstrap.Modal(modalEl);
            modal.show();
        }

        document.addEventListener('click', function (event) {
            var autosaveButton = event.target.closest('[data-apply-autosave]');
            if (autosaveButton) {
                event.preventDefault();
                var apply = document.getElementById('autosave-apply');
                if (apply) {
                    apply.click();
                }
                return;
            }

            var trigger = event.target.closest('[data-revision-preview], [data-revision-diff]');
            if (!trigger) {
                return;
            }

            event.preventDefault();

            var url = trigger.getAttribute('data-revision-preview') || trigger.getAttribute('data-revision-diff');
            var moment = trigger.getAttribute('data-revision-title') || '';
            var current = ++request;

            if (title) {
                title.textContent = moment ? defaultTitle + ' · ' + moment : defaultTitle;
            }
            body.textContent = '';
            var loading = document.createElement('div');
            loading.className = 'text-secondary small';
            loading.textContent = body.getAttribute('data-loading') || '';
            body.appendChild(loading);

            show();

            fetch(url, {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (response) {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }
                return response.text();
            }).then(function (html) {
                if (current !== request) {
                    return;
                }
                body.innerHTML = html;
            }).catch(function () {
                if (current !== request) {
                    return;
                }
                body.textContent = '';
                var error = document.createElement('div');
                error.className = 'alert alert-danger mb-0';
                error.textContent = modalEl.getAttribute('data-error-text') || 'Не удалось загрузить версию.';
                body.appendChild(error);
            });
        });
    });
})();
