// Комментарии: инлайн-правка и точный переход по якорю под закреплённой шапкой.
(function () {
    'use strict';

    function formFor(id) {
        return document.querySelector('[data-comment-edit-form="' + id + '"]');
    }

    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!(target instanceof Element)) {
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
