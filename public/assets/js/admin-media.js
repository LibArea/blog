/* Загрузка изображений на странице медиабиблиотеки админки. */
(function () {
    'use strict';

    function init() {
        var form = document.getElementById('media-upload');
        if (!form) {
            return;
        }

        var input = form.querySelector('input[type="file"]');
        var status = document.getElementById('media-upload-status');
        var csrf = form.querySelector('input[name="csrf"]');
        if (!input) {
            return;
        }

        input.addEventListener('change', function () {
            if (!input.files || !input.files.length) {
                return;
            }

            var fd = new FormData();
            fd.append('file', input.files[0]);

            if (status) {
                status.textContent = 'Загрузка…';
            }

            fetch('/admin/media/upload', {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrf ? csrf.value : '' },
                body: fd,
                credentials: 'same-origin'
            }).then(function (r) {
                return r.json();
            }).then(function (data) {
                if (data && data.success) {
                    window.location.reload();
                } else if (status) {
                    status.textContent = (data && data.message) ? data.message : 'Ошибка загрузки';
                }
            }).catch(function () {
                if (status) {
                    status.textContent = 'Ошибка сети';
                }
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();