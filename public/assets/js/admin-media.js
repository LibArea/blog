/* Медиатека: загрузка, копирование ссылок, массовый выбор, обложка. */
(function () {
    'use strict';

    function copyText(text) {
        if (!text) {
            return Promise.resolve();
        }

        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }

        return new Promise(function (resolve) {
            var area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            try {
                document.execCommand('copy');
            } catch (e) {
                /* игнорируем */
            }
            document.body.removeChild(area);
            resolve();
        });
    }

    function initUpload() {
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

        form.addEventListener('submit', function (event) {
            event.preventDefault();
        });

        input.addEventListener('change', function () {
            if (!input.files || !input.files.length) {
                return;
            }

            var files = Array.prototype.slice.call(input.files);
            var index = 0;
            var done = 0;
            var lastError = '';

            function uploadNext() {
                if (index >= files.length) {
                    if (done > 0) {
                        window.location.reload();
                    } else if (status) {
                        status.textContent = lastError || 'Ошибка загрузки';
                    }
                    return;
                }

                var fd = new FormData();
                fd.append('file', files[index]);
                if (status) {
                    status.textContent = 'Загрузка ' + (index + 1) + ' из ' + files.length + '…';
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
                        done++;
                    } else {
                        lastError = (data && data.message) ? data.message : 'Ошибка загрузки';
                    }
                    index++;
                    uploadNext();
                }).catch(function () {
                    lastError = 'Ошибка сети';
                    index++;
                    uploadNext();
                });
            }

            uploadNext();
        });

    }

    function initCopy() {
        document.addEventListener('click', function (event) {
            var button = event.target.closest('[data-copy], [data-copy-md]');
            if (!button) {
                return;
            }

            var value = button.getAttribute('data-copy');
            if (value === null) {
                value = button.getAttribute('data-copy-md');
            }

            copyText(value).then(function () {
                var original = button.innerHTML;
                button.innerHTML = '<i class="bi bi-check2"></i>';
                setTimeout(function () {
                    button.innerHTML = original;
                }, 1200);
            });
        });
    }

    function initBulk() {
        var all = document.getElementById('media-select-all');
        if (!all) {
            return;
        }

        var boxes = Array.prototype.slice.call(document.querySelectorAll('.media-select'));

        all.addEventListener('change', function () {
            boxes.forEach(function (box) {
                box.checked = all.checked;
            });
        });

        boxes.forEach(function (box) {
            box.addEventListener('change', function () {
                all.checked = boxes.length > 0 && boxes.every(function (item) {
                    return item.checked;
                });
            });
        });
    }

    function initCover() {
        var modal = document.getElementById('media-cover');
        var field = document.getElementById('media-cover-id');
        if (!modal || !field) {
            return;
        }

        document.addEventListener('click', function (event) {
            var button = event.target.closest('[data-cover-id]');
            if (button) {
                field.value = button.getAttribute('data-cover-id');
            }
        });
    }

    function init() {
        initUpload();
        initCopy();
        initBulk();
        initCover();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
