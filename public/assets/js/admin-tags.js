/* Подсказки существующих тегов у поля ввода. */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var wrap = document.querySelector('[data-tags-autocomplete]');
        if (!wrap) {
            return;
        }

        var input = wrap.querySelector('input');
        if (!input) {
            return;
        }

        var url = wrap.getAttribute('data-fetch-url') || '/admin/tags/suggest';
        var list = document.createElement('div');
        list.className = 'tags-suggest dropdown-menu';
        list.hidden = true;
        wrap.appendChild(list);

        var timer = null;
        var request = 0;
        var items = [];
        var active = -1;

        function currentToken() {
            var value = input.value;
            var comma = value.lastIndexOf(',');
            return {
                text: (comma === -1 ? value : value.slice(comma + 1)).trim(),
                start: comma + 1
            };
        }

        function existing() {
            return input.value.split(',').map(function (part) {
                return part.trim().toLowerCase();
            }).filter(Boolean);
        }

        function hide() {
            list.hidden = true;
            active = -1;
            items = [];
        }

        function apply(item) {
            var token = currentToken();
            var before = input.value.slice(0, token.start);
            var rest = input.value.split(',');
            rest.pop();

            var head = before.replace(/[\s,]+$/, '');
            var parts = [];
            if (head !== '') {
                parts.push(head);
            }
            parts.push(item.name);

            input.value = parts.join(', ') + ', ';
            input.focus();
            hide();

            try {
                input.setSelectionRange(input.value.length, input.value.length);
            } catch (e) {
                /* старые браузеры */
            }
        }

        function render() {
            list.textContent = '';

            if (!items.length) {
                hide();
                return;
            }

            items.forEach(function (item, index) {
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'dropdown-item tags-suggest-item' + (index === active ? ' active' : '');

                var name = document.createElement('span');
                name.textContent = item.name;

                var count = document.createElement('span');
                count.className = 'tags-suggest-count';
                count.textContent = String(item.count || 0);

                button.appendChild(name);
                button.appendChild(count);

                button.addEventListener('mousedown', function (event) {
                    event.preventDefault();
                    apply(item);
                });

                list.appendChild(button);
            });

            list.hidden = false;
        }

        function load() {
            var token = currentToken().text;
            if (token.length < 1) {
                hide();
                return;
            }

            var query = ++request;

            fetch(url + '?q=' + encodeURIComponent(token), {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (response) {
                return response.json();
            }).then(function (data) {
                if (query !== request) {
                    return;
                }

                var taken = existing();
                items = (data.items || []).filter(function (item) {
                    return taken.indexOf(String(item.name).toLowerCase()) === -1
                        && String(item.name).toLowerCase() !== token.toLowerCase();
                });
                active = -1;
                render();
            }).catch(function () {
                hide();
            });
        }

        input.setAttribute('autocomplete', 'off');

        input.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(load, 200);
        });

        input.addEventListener('keydown', function (event) {
            if (list.hidden || !items.length) {
                if (event.key === 'Enter' && !list.hidden) {
                    event.preventDefault();
                }
                return;
            }

            if (event.key === 'ArrowDown') {
                event.preventDefault();
                active = (active + 1) % items.length;
                render();
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                active = active <= 0 ? items.length - 1 : active - 1;
                render();
            } else if (event.key === 'Enter' || event.key === 'Tab') {
                if (active >= 0) {
                    event.preventDefault();
                    apply(items[active]);
                }
            } else if (event.key === 'Escape') {
                hide();
            }
        });

        input.addEventListener('blur', function () {
            setTimeout(hide, 120);
        });
    });
})();
