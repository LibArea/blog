(function () {
    'use strict';

    var root = document.documentElement;
    var storageKey = 't11-dark-mode';

    function storedMode() {
        try {
            return window.localStorage.getItem(storageKey);
        } catch (e) {
            return null;
        }
    }

    function applyMode(dark) {
        root.classList.toggle('t11-dark', dark);

        var button = document.querySelector('[data-t11-mode]');
        if (button) {
            button.setAttribute('aria-pressed', dark ? 'true' : 'false');
        }
    }

    applyMode(storedMode() === 'dark');

    document.addEventListener('DOMContentLoaded', function () {
        var button = document.querySelector('[data-t11-mode]');
        if (button) {
            button.addEventListener('click', function () {
                var dark = !root.classList.contains('t11-dark');
                applyMode(dark);

                try {
                    window.localStorage.setItem(storageKey, dark ? 'dark' : 'light');
                } catch (e) {
                    // Приватный режим: тема работает до перезагрузки.
                }
            });
        }

        var entries = document.querySelectorAll('[data-collapse]');
        Array.prototype.forEach.call(entries, function (content) {
            if (content.scrollHeight < 460) {
                return;
            }

            var target = document.createElement('div');
            target.className = 'entry-collapse-target is-collapsed';

            while (content.firstChild) {
                target.appendChild(content.firstChild);
            }

            content.appendChild(target);

            var buttonEl = document.createElement('button');
            buttonEl.type = 'button';
            buttonEl.className = 'entry-toggle';
            buttonEl.textContent = content.getAttribute('data-more') || 'Read more';
            buttonEl.setAttribute('aria-expanded', 'false');
            content.appendChild(buttonEl);

            buttonEl.addEventListener('click', function () {
                var collapsed = target.classList.toggle('is-collapsed');
                buttonEl.textContent = collapsed
                    ? (content.getAttribute('data-more') || 'Read more')
                    : (content.getAttribute('data-less') || 'Show less');
                buttonEl.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            });
        });
    });
})();
