(function () {
    'use strict';

    var STORAGE_KEY = 'theme';

    function currentTheme() {
        var theme = localStorage.getItem(STORAGE_KEY);
        if (theme !== 'light' && theme !== 'dark') {
            theme = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
        }
        return theme;
    }

    function apply(theme) {
        document.documentElement.setAttribute('data-theme', theme);
        document.documentElement.setAttribute('data-bs-theme', theme);
    }

    // Применяем сразу, чтобы не было мигания.
    apply(currentTheme());

    function bindToggle() {
        var btn = document.querySelector('[data-theme-toggle]');
        if (!btn) {
            return;
        }
        btn.addEventListener('click', function () {
            var next = currentTheme() === 'dark' ? 'light' : 'dark';
            localStorage.setItem(STORAGE_KEY, next);
            apply(next);
        });
    }

    // Ответ на конкретный комментарий: подставляем parent_id и показываем плашку.
    function bindReply() {
        var parent = document.getElementById('comment-parent');
        var note = document.getElementById('comment-reply-note');
        var author = document.getElementById('comment-reply-author');
        var cancel = document.getElementById('comment-reply-cancel');

        if (!parent || !note) {
            return;
        }

        document.addEventListener('click', function (event) {
            var button = event.target.closest('[data-reply-to]');
            if (!button) {
                return;
            }
            event.preventDefault();

            parent.value = button.getAttribute('data-reply-to') || '';
            if (author) {
                author.textContent = button.getAttribute('data-reply-author') || '';
            }
            note.classList.remove('d-none');
            note.classList.add('d-flex');

            var form = document.getElementById('comment-parent').closest('form');
            if (form) {
                form.scrollIntoView({ behavior: 'smooth', block: 'center' });
                var field = form.querySelector('textarea[name="content"]');
                if (field) {
                    field.focus();
                }
            }
        });

        if (cancel) {
            cancel.addEventListener('click', function () {
                parent.value = '';
                note.classList.add('d-none');
                note.classList.remove('d-flex');
            });
        }
    }

    // Полоса прогресса чтения (тема включает её через data-progress="1").
    function initProgress() {
        if (document.body.getAttribute('data-progress') !== '1') {
            return;
        }

        var bar = document.getElementById('reading-progress');
        if (!bar) {
            return;
        }

        function update() {
            var height = document.documentElement.scrollHeight - window.innerHeight;
            var value = height > 0 ? (window.scrollY / height) * 100 : 0;
            bar.style.width = Math.min(100, Math.max(0, value)) + '%';
        }

        window.addEventListener('scroll', update, { passive: true });
        window.addEventListener('resize', update);
        update();
    }

    // Кнопки «скопировать» рядом с секретом TOTP: без inline-обработчиков,
    // чтобы работало под строгим CSP (script-src 'self').
    function bindCopy() {
        var buttons = document.querySelectorAll('[data-copy-target]');
        for (var i = 0; i < buttons.length; i++) {
            buttons[i].addEventListener('click', function () {
                var target = document.getElementById(this.getAttribute('data-copy-target'));
                if (!target) {
                    return;
                }
                var text = target.textContent.trim();
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(text);
                    return;
                }
                var area = document.createElement('textarea');
                area.value = text;
                document.body.appendChild(area);
                area.select();
                try {
                    document.execCommand('copy');
                } catch (e) {}
                document.body.removeChild(area);
            });
        }
    }

    // Выпадающее меню пользователя в шапке.
    function closeUserMenu(menu) {
        var toggle = menu.querySelector('[data-user-menu-toggle]');
        var panel = menu.querySelector('.user-menu__panel');

        if (!toggle || !panel) {
            return;
        }

        panel.hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
    }

    function bindUserMenu() {
        var menus = document.querySelectorAll('[data-user-menu]');
        if (!menus.length) {
            return;
        }

        for (var i = 0; i < menus.length; i++) {
            (function (menu) {
                var toggle = menu.querySelector('[data-user-menu-toggle]');
                var panel = menu.querySelector('.user-menu__panel');

                if (!toggle || !panel) {
                    return;
                }

                toggle.addEventListener('click', function (event) {
                    event.stopPropagation();

                    var notifyMenus = document.querySelectorAll('[data-notify-menu]');
                    for (var n = 0; n < notifyMenus.length; n++) {
                        closeNotifyMenu(notifyMenus[n]);
                    }

                    var open = panel.hidden;
                    panel.hidden = !open;
                    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                });

                panel.addEventListener('keydown', function (event) {
                    if (event.key === 'Escape') {
                        closeUserMenu(menu);
                        toggle.focus();
                    }
                });
            })(menus[i]);
        }

        // Клик мимо меню и Escape закрывают его.
        document.addEventListener('click', function (event) {
            var all = document.querySelectorAll('[data-user-menu]');
            for (var j = 0; j < all.length; j++) {
                if (!all[j].contains(event.target)) {
                    closeUserMenu(all[j]);
                }
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape') {
                return;
            }
            var all = document.querySelectorAll('[data-user-menu]');
            for (var k = 0; k < all.length; k++) {
                closeUserMenu(all[k]);
            }
        });
    }

    // Выпадающий список уведомлений (колокольчик).
    function closeNotifyMenu(menu) {
        var toggle = menu.querySelector('[data-notify-toggle]');
        var panel = menu.querySelector('.notify-menu__panel');

        if (!toggle || !panel) {
            return;
        }

        panel.hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
    }

    function bindNotifyMenu() {
        var menus = document.querySelectorAll('[data-notify-menu]');
        if (!menus.length) {
            return;
        }

        for (var i = 0; i < menus.length; i++) {
            (function (menu) {
                var toggle = menu.querySelector('[data-notify-toggle]');
                var panel = menu.querySelector('.notify-menu__panel');

                if (!toggle || !panel) {
                    return;
                }

                toggle.addEventListener('click', function (event) {
                    event.stopPropagation();

                    var userMenus = document.querySelectorAll('[data-user-menu]');
                    for (var u = 0; u < userMenus.length; u++) {
                        closeUserMenu(userMenus[u]);
                    }

                    var open = panel.hidden;
                    panel.hidden = !open;
                    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                });

                panel.addEventListener('keydown', function (event) {
                    if (event.key === 'Escape') {
                        closeNotifyMenu(menu);
                        toggle.focus();
                    }
                });
            })(menus[i]);
        }

        document.addEventListener('click', function (event) {
            var all = document.querySelectorAll('[data-notify-menu]');
            for (var j = 0; j < all.length; j++) {
                if (!all[j].contains(event.target)) {
                    closeNotifyMenu(all[j]);
                }
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape') {
                return;
            }
            var all = document.querySelectorAll('[data-notify-menu]');
            for (var k = 0; k < all.length; k++) {
                closeNotifyMenu(all[k]);
            }
        });
    }

    function init() {
        bindToggle();
        bindReply();
        bindCopy();
        bindUserMenu();
        bindNotifyMenu();
        initProgress();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function () {
        if (!localStorage.getItem(STORAGE_KEY)) {
            apply(currentTheme());
        }
    });
})();