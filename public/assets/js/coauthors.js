/* Поиск пользователей в поле «Соавторы». */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-coauthors]').forEach(function (wrap) {
            var input = wrap.querySelector('[data-coauthors-search]');
            var select = wrap.querySelector('[data-coauthors-select]');
            var notFound = wrap.querySelector('[data-coauthors-not-found]');
            if (!input || !select) {
                return;
            }

            var url = wrap.getAttribute('data-suggest-url') || '/admin/coauthors/suggest';
            var timer = null;
            var seq = 0;
            var loading = false;
            var serverMatches = {};

            function normalize(text) {
                return String(text || '').toLocaleLowerCase('ru').trim();
            }

            function options() {
                return Array.prototype.slice.call(select.options);
            }

            function removeDynamic() {
                options().forEach(function (option) {
                    if (option.getAttribute('data-dynamic') === '1' && !option.selected) {
                        option.remove();
                    }
                });
            }

            function ensureOption(item) {
                var value = String(item.id);
                var exists = options().some(function (option) {
                    return option.value === value;
                });
                if (exists) {
                    return;
                }

                var option = document.createElement('option');
                option.value = value;
                option.textContent = String(item.username) + ' — ' + String(item.role || '');
                option.setAttribute('data-dynamic', '1');
                select.appendChild(option);
            }

            function applyFilter(query) {
                var visible = 0;
                options().forEach(function (option) {
                    var matched = query === ''
                        || option.selected
                        || serverMatches[option.value] === true
                        || normalize(option.textContent).indexOf(query) !== -1;
                    option.hidden = !matched;
                    option.style.display = matched ? '' : 'none';
                    if (matched) {
                        visible++;
                    }
                });

                if (notFound) {
                    notFound.classList.toggle('d-none', query === '' || visible > 0 || loading);
                }
            }

            function load(query) {
                var token = seq;
                loading = true;
                applyFilter(query);

                fetch(url + '?q=' + encodeURIComponent(query), {
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                }).then(function (response) {
                    if (!response.ok) {
                        throw new Error('HTTP ' + response.status);
                    }
                    return response.json();
                }).then(function (data) {
                    if (token !== seq) {
                        return;
                    }
                    loading = false;
                    serverMatches = {};
                    (data.items || []).forEach(function (item) {
                        serverMatches[String(item.id)] = true;
                        ensureOption(item);
                    });
                    applyFilter(query);
                }).catch(function () {
                    if (token !== seq) {
                        return;
                    }
                    loading = false;
                    applyFilter(query);
                });
            }

            input.setAttribute('autocomplete', 'off');
            input.addEventListener('input', function () {
                var query = normalize(input.value);
                seq++;
                loading = false;
                serverMatches = {};
                clearTimeout(timer);
                removeDynamic();
                applyFilter(query);

                if (query === '') {
                    return;
                }

                timer = setTimeout(function () {
                    load(query);
                }, 200);
            });
        });
    });
})();
