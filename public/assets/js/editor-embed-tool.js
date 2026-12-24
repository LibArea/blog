/* Блок «Встройка» для EditorJS: ссылка на видео или пост превращается в iframe.
   Общий класс для админки (admin-editor.js) и публикации с фронта (publish.js).
   Провайдер и адрес iframe определяет сервер по config/embeds.php, поэтому
   смена правил не требует правки редактора. */
(function () {
    'use strict';

    function isRussian() {
        return (document.documentElement.lang || '').toLowerCase().indexOf('ru') === 0;
    }

    function uiText(ru, en) {
        return isRussian() ? ru : en;
    }

    function safeRatio(value) {
        var ratio = String(value || '').replace(/[^a-z0-9_-]/gi, '');
        return ratio || '16x9';
    }

    class EmbedTool {
        static get toolbox() {
            return {
                title: uiText('Встройка', 'Embed'),
                icon: '<svg width="17" height="15" viewBox="0 0 17 15" xmlns="http://www.w3.org/2000/svg"><rect x="1" y="1" width="15" height="13" rx="2" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M6.5 4.5v6l5-3z" fill="currentColor"/></svg>'
            };
        }

        constructor({ data, config, api }) {
            this.api = api;
            this.config = config || {};
            this.data = this.normalize(data);
            this.embed = null;
            this.loading = false;
            this.wrap = null;
            this.input = null;
            this.button = null;
            this.status = null;
        }

        normalize(data) {
            data = data && typeof data === 'object' ? data : {};
            return { url: data.url ? String(data.url) : '' };
        }

        endpoint() {
            return this.config.endpoint || '/admin/posts/embed-preview';
        }

        render() {
            var wrap = document.createElement('div');
            wrap.className = 'cdx-embed';
            this.wrap = wrap;

            if (this.embed) {
                this.renderPreview(wrap);
            } else {
                this.renderForm(wrap);
                if (this.data.url) {
                    this.load(this.data.url);
                }
            }

            return wrap;
        }

        renderForm(wrap) {
            var self = this;
            wrap.textContent = '';

            var form = document.createElement('div');
            form.className = 'cdx-embed-form';

            var input = document.createElement('input');
            input.type = 'text';
            input.className = 'cdx-embed-input';
            input.value = this.data.url || '';
            input.placeholder = uiText('Вставьте ссылку на видео или пост', 'Paste a video or post link');
            input.setAttribute('aria-label', uiText('Ссылка для встройки', 'Embed link'));

            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-sm btn-outline-secondary cdx-embed-fetch';
            button.textContent = uiText('Показать', 'Show');

            var status = document.createElement('div');
            status.className = 'cdx-embed-status';
            status.setAttribute('role', 'status');
            status.hidden = true;

            this.input = input;
            this.button = button;
            this.status = status;

            function showStatus(message) {
                status.textContent = message;
                status.hidden = false;
            }

            function load() {
                var value = input.value.trim();
                if (!value) {
                    showStatus(uiText('Вставьте ссылку на видео или пост.', 'Paste a video or post link.'));
                    input.focus();
                    return;
                }
                self.load(value);
            }

            button.addEventListener('click', load);
            input.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    load();
                }
            });
            input.addEventListener('paste', function () {
                setTimeout(load, 0);
            });

            form.appendChild(input);
            form.appendChild(button);
            wrap.appendChild(form);
            wrap.appendChild(status);
            input.focus();
        }

        load(value) {
            var self = this;
            var wrap = this.wrap;
            if (!wrap || this.loading) {
                return;
            }

            var status = this.status;
            var input = this.input;
            var button = this.button;

            function setBusy(busy) {
                self.loading = busy;
                if (input) {
                    input.disabled = busy;
                }
                if (button) {
                    button.disabled = busy;
                }
            }

            function showStatus(message) {
                if (status) {
                    status.textContent = message;
                    status.hidden = false;
                }
            }

            if (status) {
                status.hidden = true;
            }
            setBusy(true);

            fetch(this.endpoint() + '?url=' + encodeURIComponent(value), {
                method: 'GET',
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            }).then(function (response) {
                if (!response.ok) {
                    return { ok: false, error: 'network' };
                }
                return response.json().catch(function () {
                    return { ok: false, error: 'network' };
                });
            }).then(function (result) {
                setBusy(false);
                if (result && result.ok && result.embed && result.embed.src) {
                    self.data = { url: value };
                    self.embed = result.embed;
                    self.renderPreview(wrap);
                    return;
                }

                var error = result && result.error ? result.error : 'network';
                if (error === 'invalid') {
                    showStatus(uiText('Некорректная ссылка.', 'Invalid link.'));
                } else if (error === 'unsupported') {
                    showStatus(uiText(
                        'Эта ссылка не поддерживается: доступны видео ВКонтакте, YouTube, Rutube и посты Telegram.',
                        'This link is not supported: VK, YouTube, Rutube videos and Telegram posts are available.'
                    ));
                } else {
                    showStatus(uiText('Не удалось проверить ссылку. Обновите страницу и попробуйте снова.', 'Could not check the link. Reload the page and try again.'));
                }
            }).catch(function () {
                setBusy(false);
                showStatus(uiText('Не удалось проверить ссылку. Попробуйте ещё раз.', 'Could not check the link. Please try again.'));
            });
        }

        renderPreview(wrap) {
            var self = this;
            wrap.textContent = '';
            this.input = null;
            this.button = null;
            this.status = null;

            var embed = this.embed;
            var ratio = safeRatio(embed.ratio);

            var preview = document.createElement('div');
            preview.className = 'cdx-embed-preview cdx-embed-preview--ratio-' + ratio;

            var frame = document.createElement('iframe');
            frame.className = 'cdx-embed-preview__frame';
            frame.src = String(embed.src || '');
            frame.title = String(embed.title || '');
            frame.setAttribute('loading', 'lazy');
            frame.setAttribute('allowfullscreen', '');
            frame.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
            if (embed.allow) {
                frame.setAttribute('allow', String(embed.allow));
            }
            preview.appendChild(frame);

            var meta = document.createElement('div');
            meta.className = 'cdx-embed-meta';

            var label = document.createElement('span');
            label.className = 'cdx-embed-meta__title';
            label.textContent = String(embed.title || '');
            meta.appendChild(label);

            var urlText = document.createElement('span');
            urlText.className = 'cdx-embed-meta__url';
            urlText.textContent = this.data.url || '';
            meta.appendChild(urlText);

            var change = document.createElement('button');
            change.type = 'button';
            change.className = 'cdx-embed-change';
            change.textContent = uiText('Изменить', 'Change');
            change.addEventListener('click', function (event) {
                event.preventDefault();
                event.stopPropagation();
                self.embed = null;
                self.renderForm(wrap);
            });
            meta.appendChild(change);

            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'cdx-embed-remove';
            remove.setAttribute('aria-label', uiText('Удалить встройку', 'Remove embed'));
            remove.title = uiText('Удалить встройку', 'Remove embed');
            remove.textContent = '×';
            remove.addEventListener('click', function (event) {
                event.preventDefault();
                event.stopPropagation();
                self.embed = null;
                self.data = self.normalize({});
                self.renderForm(wrap);
            });
            meta.appendChild(remove);

            wrap.appendChild(preview);
            wrap.appendChild(meta);
        }

        save() {
            if (!this.data.url) {
                return {};
            }
            return { url: this.data.url };
        }
    }

    window.EmbedTool = EmbedTool;
})();
