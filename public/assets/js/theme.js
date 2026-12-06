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

    function init() {
        bindToggle();
        bindReply();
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