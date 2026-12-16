// Комментарии: инлайн-правка, свёртывание веток и точный переход по якорю под закреплённой шапкой.
(function () {
    'use strict';

    function formFor(id) {
        return document.querySelector('[data-comment-edit-form="' + id + '"]');
    }

    function setCollapsed(button, collapsed, persist) {
        var id = button.getAttribute('data-comment-collapse');
        var children = document.getElementById('comment-children-' + id);
        var item = document.getElementById('comment-' + id);
        if (!children) {
            return;
        }

        children.hidden = collapsed;
        if (item) {
            item.classList.toggle('is-collapsed', collapsed);
        }
        button.setAttribute('aria-expanded', collapsed ? 'false' : 'true');

        var label = button.querySelector('[data-comment-collapse-label]');
        if (label) {
            label.textContent = button.getAttribute(collapsed ? 'data-label-expand' : 'data-label-collapse') || '';
        }

        if (persist) {
            try {
                if (collapsed) {
                    window.localStorage.setItem('comment-collapsed:' + id, '1');
                } else {
                    window.localStorage.removeItem('comment-collapsed:' + id);
                }
            } catch (e) {
                // Хранилище недоступно — состояние живёт до перезагрузки.
            }
        }
    }

    function restoreCollapsed() {
        var buttons = document.querySelectorAll('[data-comment-collapse]');
        for (var i = 0; i < buttons.length; i++) {
            var id = buttons[i].getAttribute('data-comment-collapse');
            try {
                if (window.localStorage.getItem('comment-collapsed:' + id) === '1') {
                    setCollapsed(buttons[i], true, false);
                }
            } catch (e) {
                return;
            }
        }
    }

    function expandPathTo(commentId) {
        var node = document.getElementById('comment-' + commentId);
        while (node) {
            var parent = node.parentElement ? node.parentElement.closest('li[id^="comment-"]') : null;
            if (!parent) {
                break;
            }
            var parentId = parent.id.replace('comment-', '');
            var button = document.querySelector('[data-comment-collapse="' + parentId + '"]');
            if (button) {
                setCollapsed(button, false, false);
            }
            node = parent;
        }
    }

    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!(target instanceof Element)) {
            return;
        }

        var collapse = target.closest('[data-comment-collapse]');
        if (collapse) {
            var collapsed = collapse.getAttribute('aria-expanded') !== 'false';
            setCollapsed(collapse, collapsed, true);
            return;
        }

        var opener = target.closest('[data-comment-edit]');
        if (opener) {
            var form = formFor(opener.getAttribute('data-comment-edit'));
            if (form) {
                form.classList.remove('d-none');
                var textarea = form.querySelector('textarea');
                if (textarea) {
                    textarea.focus();
                    textarea.setSelectionRange(textarea.value.length, textarea.value.length);
                }
            }
            return;
        }

        var cancel = target.closest('[data-comment-edit-cancel]');
        if (cancel) {
            var own = cancel.closest('[data-comment-edit-form]');
            if (own) {
                own.classList.add('d-none');
            }
        }
    });

    // Ответ на комментарий: подставляем parent_id и показываем плашку.
    // Обработчик общий для всех тем, включая minimal и notebook без theme.js.
    function bindReply() {
        var parent = document.getElementById('comment-parent');
        var note = document.getElementById('comment-reply-note');
        var author = document.getElementById('comment-reply-author');
        var cancel = document.getElementById('comment-reply-cancel');

        if (!parent || !note) {
            return;
        }

        document.addEventListener('click', function (event) {
            var target = event.target;
            if (!(target instanceof Element)) {
                return;
            }
            var button = target.closest('[data-reply-to]');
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

            var form = parent.closest('form');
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

    // Высота закреплённых сверху панелей: sticky/fixed элементы, которые
    // перекрывают верх окна в момент перехода по якорю.
    function topOverlayHeight() {
        var height = 0;
        var nodes = document.querySelectorAll('body > *, header, nav, aside, .sticky-top, .fixed-top, [data-sticky]');

        for (var i = 0; i < nodes.length; i++) {
            var node = nodes[i];
            var style = window.getComputedStyle(node);
            var pinned = style.position === 'sticky' || style.position === 'fixed';

            if (!pinned || style.display === 'none' || style.visibility === 'hidden') {
                continue;
            }

            var rect = node.getBoundingClientRect();
            if (rect.top <= 0 && rect.bottom > height) {
                height = rect.bottom;
            }
        }

        return height;
    }

    function scrollToHashComment() {
        var match = /^#comment-(\d+)$/.exec(window.location.hash);
        if (!match) {
            return;
        }

        var comment = document.getElementById('comment-' + match[1]);
        if (!comment) {
            return;
        }

        expandPathTo(match[1]);

        var top = comment.getBoundingClientRect().top + window.pageYOffset - topOverlayHeight() - 12;
        top = top > 0 ? top : 0;

        // В темах включён scroll-behavior: smooth, а нужен точный переход сразу.
        var root = document.documentElement;
        var previous = root.style.scrollBehavior;
        root.style.scrollBehavior = 'auto';
        window.scrollTo(0, top);
        root.style.scrollBehavior = previous;
    }

    // Плавная прокрутка браузера может «доиграть» после нашей правки,
    // а картинки сдвигают разметку — поэтому выравниваем несколько раз.
    function alignHashComment() {
        scrollToHashComment();
        window.setTimeout(scrollToHashComment, 400);
        window.setTimeout(scrollToHashComment, 1200);
        watchImages();
    }

    // Ленивые картинки доезжают позже и сдвигают текст: после каждой
    // догруженной картинки выравниваем комментарий ещё раз.
    function watchImages() {
        if (window.location.hash.indexOf('#comment-') !== 0) {
            return;
        }

        var images = document.images;
        for (var i = 0; i < images.length; i++) {
            if (images[i].complete) {
                continue;
            }
            images[i].addEventListener('load', scrollToHashComment);
            images[i].addEventListener('error', scrollToHashComment);
        }
    }

    bindReply();
    restoreCollapsed();

    if (window.location.hash.indexOf('#comment-') === 0) {
        alignHashComment();
        window.addEventListener('load', alignHashComment);
    }

    window.addEventListener('hashchange', alignHashComment);

    // Переход после правки/удаления из кабинета и истории браузера.
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            scrollToHashComment();
        }
    });
}());
