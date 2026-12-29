(function () {
    'use strict';

    /*
     * Лёгкий лайтбокс для галерей в тексте записи (.m-gallery).
     *
     * По клику на картинку открывается полноразмерная версия в светлом окне
     * поверх страницы; стрелки ←/→ листают остальные фото текущей галереи,
     * индикатор показывает «N / M», Esc или клик по фону закрывают.
     *
     * Скрипт самодостаточен: без внешних библиотек, CSP script-src 'self'
     * соблюдён. Работает на любой теме.
     */

    var overlay = null;
    var lastFocus = null;
    var state = { images: [], index: 0 };

    function collectImages(link) {
        var figure = link.closest('.m-gallery');
        if (!figure) {
            return [{ url: link.getAttribute('href') || '', alt: '', link: link }];
        }
        var items = Array.prototype.slice.call(figure.querySelectorAll('a.m-gallery-link'));
        if (items.length === 0) {
            return [{ url: link.getAttribute('href') || '', alt: '', link: link }];
        }
        return items.map(function (a) {
            var img = a.querySelector('img');
            return {
                url: a.getAttribute('href') || '',
                alt: img ? (img.getAttribute('alt') || '') : '',
                link: a
            };
        });
    }

    // Индекс стартовой миниатюры определяется по самому DOM-элементу ссылки,
    // а не по alt: пустые и совпадающие alt не должны путать позицию.
    function buildState(startLink) {
        state.images = collectImages(startLink);
        state.index = 0;
        for (var i = 0; i < state.images.length; i++) {
            if (state.images[i].link === startLink) {
                state.index = i;
                break;
            }
        }
    }

    function open(startLink) {
        buildState(startLink);
        lastFocus = document.activeElement || startLink;

        if (!overlay) {
            overlay = document.createElement('div');
            overlay.className = 'm-lightbox';
        }
        overlay.textContent = '';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.setAttribute('aria-label', 'Просмотр изображения');

        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'm-lightbox-close';
        close.setAttribute('aria-label', 'Закрыть');
        close.textContent = '×';

        var img = document.createElement('img');
        img.className = 'm-lightbox-img';
        img.alt = '';

        var counter = document.createElement('div');
        counter.className = 'm-lightbox-counter';

        var prev = document.createElement('button');
        prev.type = 'button';
        prev.className = 'm-lightbox-nav m-lightbox-prev';
        prev.setAttribute('aria-label', 'Предыдущая');
        prev.innerHTML = '&#8249;';

        var next = document.createElement('button');
        next.type = 'button';
        next.className = 'm-lightbox-nav m-lightbox-next';
        next.setAttribute('aria-label', 'Следующая');
        next.innerHTML = '&#8250;';

        overlay.appendChild(close);
        overlay.appendChild(prev);
        overlay.appendChild(img);
        overlay.appendChild(next);
        overlay.appendChild(counter);
        document.body.appendChild(overlay);

        render();
        close.focus();
    }

    function render() {
        if (!overlay) {
            return;
        }
        var current = state.images[state.index];
        var img = overlay.querySelector('.m-lightbox-img');
        if (img) {
            img.src = current ? current.url : '';
            img.alt = current ? current.alt : '';
        }

        var counter = overlay.querySelector('.m-lightbox-counter');
        if (counter) {
            counter.textContent = (state.index + 1) + ' / ' + (state.images.length || 1);
        }

        var showNav = state.images.length > 1;
        var prev = overlay.querySelector('.m-lightbox-prev');
        var next = overlay.querySelector('.m-lightbox-next');
        if (prev) {
            prev.style.display = showNav ? '' : 'none';
        }
        if (next) {
            next.style.display = showNav ? '' : 'none';
        }
    }

    function step(delta) {
        if (state.images.length < 2) {
            return;
        }
        state.index = (state.index + delta + state.images.length) % state.images.length;
        render();
    }

    function closeOverlay() {
        if (overlay) {
            overlay.remove();
            overlay = null;
        }
        if (lastFocus && typeof lastFocus.focus === 'function' && document.contains(lastFocus)) {
            lastFocus.focus();
        }
        lastFocus = null;
    }

    // Единственный делегированный обработчик: открытие, навигация, закрытие.
    document.addEventListener('click', function (event) {
        var link = event.target.closest('a.m-gallery-link');
        if (link) {
            event.preventDefault();
            open(link);
            return;
        }

        if (event.target.classList.contains('m-lightbox-close')) {
            closeOverlay();
            return;
        }
        if (event.target.classList.contains('m-lightbox-prev')) {
            step(-1);
            return;
        }
        if (event.target.classList.contains('m-lightbox-next')) {
            step(1);
            return;
        }
        // По клику по затемнению (но не по самой картинке) — закрыть.
        if (event.target === overlay) {
            closeOverlay();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (!overlay) {
            return;
        }
        if (event.key === 'Escape') {
            closeOverlay();
        } else if (event.key === 'ArrowLeft') {
            step(-1);
        } else if (event.key === 'ArrowRight') {
            step(1);
        } else if (event.key === 'Tab') {
            var focusable = Array.prototype.slice.call(overlay.querySelectorAll('button'));
            if (focusable.length === 0) {
                return;
            }
            var first = focusable[0];
            var last = focusable[focusable.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    });
})();