/* Массовые действия в списке постов: «выбрать все» и подтверждение. */
(function () {
    'use strict';

    function init() {
        var form = document.getElementById('posts-bulk');
        var all = document.getElementById('posts-select-all');
        if (!form || !all) {
            return;
        }

        var boxes = Array.prototype.slice.call(form.querySelectorAll('.posts-select'));

        function syncAll() {
            var checked = boxes.filter(function (b) { return b.checked; }).length;
            all.checked = boxes.length > 0 && checked === boxes.length;
            all.indeterminate = checked > 0 && checked < boxes.length;
        }

        all.addEventListener('change', function () {
            boxes.forEach(function (box) { box.checked = all.checked; });
        });

        boxes.forEach(function (box) {
            box.addEventListener('change', syncAll);
        });

        form.addEventListener('submit', function (event) {
            var action = form.querySelector('select[name="action"]');
            var checked = boxes.filter(function (b) { return b.checked; }).length;

            if (!action || !action.value || checked === 0) {
                event.preventDefault();
                window.alert('Выберите посты и действие.');
                return;
            }

            if (action.value === 'trash' && !window.confirm('Переместить выбранные посты в корзину?')) {
                event.preventDefault();
            }
        });

        syncAll();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
