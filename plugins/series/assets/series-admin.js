(function () {
    'use strict';

    var select = document.querySelector('[data-series-picker]');
    if (!select) {
        return;
    }

    var title = document.getElementById('series_title');
    var slug = document.getElementById('series_slug');
    if (!title || !slug) {
        return;
    }

    select.addEventListener('change', function () {
        var option = select.options[select.selectedIndex];
        if (!option || option.value === '') {
            return;
        }

        title.value = option.dataset.title || option.value;
        slug.value = option.value;
        title.dispatchEvent(new Event('input', {bubbles: true}));
        slug.dispatchEvent(new Event('input', {bubbles: true}));
    });
})();
