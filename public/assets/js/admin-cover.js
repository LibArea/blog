/* Обложка записи: выбор из общей медиатеки. */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var field = document.getElementById('cover-field');
        if (!field || !window.MediaPicker) {
            return;
        }

        var input = document.getElementById('cover_id');
        var preview = document.getElementById('cover-preview');
        var noCoverText = field.getAttribute('data-none-text') || '';

        function placeholder() {
            var box = document.createElement('div');
            box.className = 'cover-placeholder';
            box.textContent = noCoverText;
            return box;
        }

        function setPreview(src) {
            preview.textContent = '';
            if (!src) {
                preview.appendChild(placeholder());
                return;
            }
            var img = document.createElement('img');
            img.className = 'img-fluid rounded';
            img.alt = '';
            img.loading = 'lazy';
            img.src = src;
            preview.appendChild(img);
        }

        var choose = document.getElementById('cover-choose');
        if (choose) {
            choose.addEventListener('click', function (event) {
                event.preventDefault();
                window.MediaPicker.open({
                    mode: 'single',
                    allowNone: true,
                    reset: true,
                    onSelect: function (items) {
                        var item = items && items[0] ? items[0] : null;
                        if (input) {
                            input.value = item ? item.id : '';
                        }
                        setPreview(item ? item.thumb : '');
                    }
                });
            });
        }

        var clear = document.getElementById('cover-clear');
        if (clear) {
            clear.addEventListener('click', function () {
                if (input) {
                    input.value = '';
                }
                setPreview('');
            });
        }
    });
})();
