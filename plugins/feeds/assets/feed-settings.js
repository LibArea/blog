(function () {
    'use strict';

    function ready(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    ready(function () {
        var dialog = document.querySelector('[data-feeds-settings-dialog]');
        if (!dialog) {
            return;
        }
        var openBtn = document.querySelector('[data-feeds-settings-open]');
        var closeBtn = dialog.querySelector('[data-feeds-settings-close]');
        var search = dialog.querySelector('[data-feeds-authors-search]');
        var list = dialog.querySelector('[data-feeds-authors-list]');
        var more = dialog.querySelector('[data-feeds-authors-more]');
        var status = dialog.querySelector('[data-feeds-authors-status]');
        if (!openBtn || !closeBtn || !search || !list || !more || !status) {
            return;
        }

        var d = dialog.dataset;
        var state = {
            page: 1,
            query: '',
            hasMore: false,
            loading: false,
            changed: false,
            seq: 0,
            controller: null
        };

        function textLabel(name, fallback) {
            return d[name] || fallback;
        }

        function setStatus(text) {
            status.textContent = text || '';
        }

        function updateSubscribeButton(btn, subscribed) {
            btn.classList.toggle('is-subscribed', subscribed);
            btn.setAttribute('data-subscribed', subscribed ? '1' : '0');
            btn.setAttribute('aria-pressed', subscribed ? 'true' : 'false');
            btn.textContent = subscribed
                ? textLabel('labelSubscribed', 'Вы подписаны')
                : textLabel('labelSubscribe', 'Подписаться');
            btn.title = subscribed ? textLabel('labelUnsubscribe', 'Отписаться') : '';
        }

        function toggleSubscribe(btn) {
            if (btn.disabled) {
                return;
            }
            var subscribed = btn.getAttribute('data-subscribed') === '1';
            var url = subscribed
                ? btn.getAttribute('data-unsubscribe-url')
                : btn.getAttribute('data-subscribe-url');
            if (!url) {
                return;
            }

            btn.disabled = true;
            var body = new URLSearchParams();
            body.append('csrf', d.csrf || '');

            fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
                },
                body: body.toString()
            })
                .then(function (response) {
                    return response.json().catch(function () {
                        return { ok: false };
                    });
                })
                .then(function (data) {
                    if (!data || !data.ok) {
                        throw new Error('subscribe_failed');
                    }
                    updateSubscribeButton(btn, !!data.subscribed);
                    state.changed = true;
                    setStatus('');
                })
                .catch(function () {
                    setStatus(textLabel('labelError', 'Не удалось загрузить список авторов.'));
                })
                .then(function () {
                    btn.disabled = false;
                });
        }

        function renderItem(item) {
            var row = document.createElement('li');
            row.className = 'plugin-feeds-pick';

            if (item.avatar_url) {
                var img = document.createElement('img');
                img.className = 'plugin-feeds-pick__avatar';
                img.src = item.avatar_url;
                img.alt = '';
                img.width = 36;
                img.height = 36;
                img.loading = 'lazy';
                img.decoding = 'async';
                row.appendChild(img);
            } else {
                var fallback = document.createElement('span');
                fallback.className = 'plugin-feeds-pick__avatar plugin-feeds-pick__avatar--fallback';
                fallback.setAttribute('aria-hidden', 'true');
                fallback.textContent = String(item.username || '?').charAt(0).toUpperCase();
                row.appendChild(fallback);
            }

            var info = document.createElement('span');
            info.className = 'plugin-feeds-pick__info';

            var link = document.createElement('a');
            link.className = 'plugin-feeds-pick__name';
            link.href = item.author_url || '#';
            link.textContent = item.username || '';
            info.appendChild(link);

            var meta = document.createElement('span');
            meta.className = 'plugin-feeds-pick__meta';
            meta.textContent = textLabel('labelPosts', 'Записей: __COUNT__')
                .replace('__COUNT__', String(item.posts_count || 0));
            info.appendChild(meta);
            row.appendChild(info);

            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn--pill btn--small plugin-feeds-pick__btn';
            btn.setAttribute('data-subscribe-url', item.subscribe_url || '');
            btn.setAttribute('data-unsubscribe-url', item.unsubscribe_url || '');
            updateSubscribeButton(btn, !!item.subscribed);
            btn.addEventListener('click', function () {
                toggleSubscribe(btn);
            });
            row.appendChild(btn);

            return row;
        }

        function load(reset) {
            state.seq += 1;
            var seq = state.seq;
            if (state.controller) {
                state.controller.abort();
            }
            var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
            state.controller = controller;
            state.loading = true;

            if (reset) {
                state.page = 1;
                state.hasMore = false;
                list.innerHTML = '';
                more.hidden = true;
            }

            setStatus(textLabel('labelLoading', 'Загружаем авторов…'));
            more.disabled = true;

            var sep = String(d.authorsUrl || '').indexOf('?') === -1 ? '?' : '&';
            var url = d.authorsUrl + sep + 'q=' + encodeURIComponent(state.query) + '&page=' + state.page;
            var options = {
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                }
            };
            if (controller) {
                options.signal = controller.signal;
            }

            fetch(url, options)
                .then(function (response) {
                    if (response.status === 401) {
                        window.location.href = '/login';
                        throw new Error('auth');
                    }
                    return response.json();
                })
                .then(function (data) {
                    if (seq !== state.seq) {
                        return;
                    }
                    if (!data || !data.ok) {
                        throw new Error('load_failed');
                    }
                    state.page = data.page || state.page;
                    state.hasMore = !!data.has_more;

                    if (reset) {
                        list.innerHTML = '';
                    }
                    if (data.items && data.items.length) {
                        data.items.forEach(function (item) {
                            list.appendChild(renderItem(item));
                        });
                    } else if (reset) {
                        var empty = document.createElement('p');
                        empty.className = 'plugin-feeds-dialog__empty';
                        empty.textContent = textLabel('labelEmpty', 'Авторы не найдены.');
                        list.appendChild(empty);
                    }

                    more.hidden = !state.hasMore;
                    setStatus('');
                })
                .catch(function (error) {
                    if (error && error.name === 'AbortError') {
                        return;
                    }
                    if (seq !== state.seq) {
                        return;
                    }
                    setStatus(textLabel('labelError', 'Не удалось загрузить список авторов.'));
                })
                .then(function () {
                    if (seq === state.seq) {
                        state.loading = false;
                        state.controller = null;
                        more.disabled = false;
                    }
                });
        }

        var searchTimer = null;
        search.addEventListener('input', function () {
            if (searchTimer) {
                window.clearTimeout(searchTimer);
            }
            searchTimer = window.setTimeout(function () {
                state.query = search.value.trim();
                load(true);
            }, 250);
        });

        more.addEventListener('click', function () {
            if (!state.hasMore || state.loading) {
                return;
            }
            state.page += 1;
            load(false);
        });

        function handleClosed() {
            openBtn.setAttribute('aria-expanded', 'false');
            if (state.changed) {
                state.changed = false;
                window.location.reload();
            }
        }

        function closeDialog() {
            if (typeof dialog.close === 'function') {
                dialog.close();
            } else {
                dialog.removeAttribute('open');
                handleClosed();
            }
        }

        openBtn.addEventListener('click', function () {
            search.value = '';
            state.query = '';
            state.changed = false;
            openBtn.setAttribute('aria-expanded', 'true');
            if (typeof dialog.showModal === 'function') {
                if (!dialog.open) {
                    dialog.showModal();
                }
            } else {
                dialog.setAttribute('open', '');
            }
            load(true);
            window.setTimeout(function () {
                search.focus();
            }, 30);
        });

        closeBtn.addEventListener('click', closeDialog);
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) {
                closeDialog();
            }
        });
        dialog.addEventListener('close', handleClosed);
    });
})();
