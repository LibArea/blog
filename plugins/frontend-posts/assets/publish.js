/* Публикация с фронта: EditorJS и отправка формы. */
(function () {
    'use strict';

    function isRussian() {
        var holder = document.getElementById('editorjs');
        var lang = holder && holder.dataset.lang ? holder.dataset.lang : (document.documentElement.lang || '');
        return lang.toLowerCase().indexOf('ru') === 0;
    }

    function uiText(ru, en) {
        return isRussian() ? ru : en;
    }

    var EDITOR_I18N = {
        messages: {
            ui: {
                blockTunes: {
                    toggler: {
                        'Click to tune': 'Настройки блока',
                        'or drag to move': 'или перетащите'
                    }
                },
                inlineToolbar: {
                    converter: { 'Convert to': 'Преобразовать в' }
                },
                toolbar: {
                    toolbox: { Add: 'Добавить' }
                },
                popover: {
                    Filter: 'Поиск',
                    'Nothing found': 'Ничего не найдено',
                    'Convert to': 'Преобразовать'
                }
            },
            toolNames: {
                Text: 'Текст',
                Heading: 'Заголовок',
                'Unordered List': 'Маркированный список',
                'Ordered List': 'Нумерованный список',
                Checklist: 'Чек-лист',
                Quote: 'Цитата',
                Code: 'Код',
                Table: 'Таблица',
                Image: 'Изображение',
                Delimiter: 'Разделитель',
                Bold: 'Жирный',
                Italic: 'Курсив',
                Link: 'Ссылка'
            },
            tools: {
                header: {
                    'Heading 2': 'Заголовок 2',
                    'Heading 3': 'Заголовок 3',
                    'Heading 4': 'Заголовок 4'
                },
                list: {
                    'Unordered': 'Маркированный',
                    'Ordered': 'Нумерованный',
                    'Checklist': 'Чек-лист',
                    'Start with': 'Начать с',
                    'Counter type': 'Тип нумерации',
                    'Numeric': 'Цифры',
                    'Lower Roman': 'Строчные римские',
                    'Upper Roman': 'Прописные римские',
                    'Lower Alpha': 'Строчные буквы',
                    'Upper Alpha': 'Прописные буквы'
                },
                quote: {
                    'Enter a quote': 'Введите цитату',
                    'Enter a caption': 'Введите подпись',
                    'Align Left': 'По левому краю',
                    'Align Center': 'По центру',
                    'Align Right': 'По правому краю'
                },
                code: {
                    'Enter a code': 'Введите код'
                },
                table: {
                    'Add column to left': 'Добавить столбец слева',
                    'Add column to right': 'Добавить столбец справа',
                    'Delete column': 'Удалить столбец',
                    'Add row above': 'Добавить строку выше',
                    'Add row below': 'Добавить строку ниже',
                    'Delete row': 'Удалить строку',
                    'Heading': 'Заголовок',
                    'With headings': 'С заголовками',
                    'Without headings': 'Без заголовков',
                    'Collapse': 'Свернуть',
                    'Stretch': 'Растянуть'
                },
                image: {
                    'Select an Image': 'Выбрать изображение',
                    'Caption': 'Подпись',
                    "Couldn’t upload image. Please try another.": 'Не удалось загрузить изображение. Попробуйте другое.',
                    'With border': 'С рамкой',
                    'Stretch image': 'Растянуть',
                    'With background': 'С фоном',
                    'With caption': 'С подписью'
                }
            },
            blockTunes: {
                delete: { 'Delete': 'Удалить', 'Click to delete': 'Удалить блок' },
                moveUp: { 'Move up': 'Выше' },
                moveDown: { 'Move down': 'Ниже' }
            }
        }
    };

    function normalizeListItems(items) {
        if (!Array.isArray(items)) {
            return [];
        }

        return items.map(function (item) {
            if (typeof item === 'string') {
                return item;
            }
            if (!item || typeof item !== 'object') {
                return '';
            }

            var meta = item.meta && typeof item.meta === 'object' ? item.meta : {};
            if (typeof item.checked === 'boolean') {
                meta.checked = item.checked;
            }

            return {
                content: String(item.content != null ? item.content : (item.text != null ? item.text : '')),
                meta: meta,
                items: normalizeListItems(item.items || [])
            };
        });
    }

    function makeListClass() {
        if (typeof EditorjsList === 'undefined') {
            return null;
        }

        return class ListBlock extends EditorjsList {
            constructor(args) {
                var data = args && args.data ? args.data : {};
                var items = normalizeListItems(data.items);

                if (items.length === 0) {
                    items = [{ content: '', meta: {}, items: [] }];
                }

                super(Object.assign({}, args, {
                    data: Object.assign({ style: 'unordered' }, data, { items: items })
                }));
            }
        };
    }

    function initCover() {
        var form = document.getElementById('post-form');
        var coverInput = document.getElementById('cover_id');
        var fileInput = document.getElementById('cover-file');
        if (!form || !coverInput || !fileInput) {
            return;
        }

        var csrfEl = form.querySelector('input[name="csrf"]');
        var token = csrfEl ? csrfEl.value : '';
        var box = document.getElementById('fp-cover');
        var img = document.getElementById('fp-cover-img');
        var clearBtn = document.getElementById('fp-cover-clear');
        var status = document.getElementById('fp-cover-status');
        var uploadUrl = fileInput.dataset.uploadUrl || '/media/upload';

        function setStatus(text) {
            if (status) {
                status.textContent = text || '';
            }
        }

        fileInput.addEventListener('change', function () {
            var file = fileInput.files && fileInput.files[0];
            if (!file) {
                return;
            }

            setStatus(uiText('Загрузка…', 'Uploading…'));
            var fd = new FormData();
            fd.append('file', file);

            fetch(uploadUrl, {
                method: 'POST',
                headers: { 'X-CSRF-Token': token },
                body: fd,
                credentials: 'same-origin'
            }).then(function (response) {
                return response.json();
            }).then(function (data) {
                if (data && data.success && data.file) {
                    coverInput.value = String(data.file.id || '');
                    if (img) {
                        img.src = data.file.url;
                        img.classList.remove('fp-hidden');
                    }
                    if (box) {
                        box.classList.remove('fp-cover--empty');
                    }
                    if (clearBtn) {
                        clearBtn.hidden = false;
                    }
                    setStatus('');
                    return;
                }

                setStatus((data && data.message) || uiText('Не удалось загрузить изображение.', 'Could not upload the image.'));
            }).catch(function () {
                setStatus(uiText('Не удалось загрузить изображение.', 'Could not upload the image.'));
            }).then(function () {
                fileInput.value = '';
            });
        });

        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                coverInput.value = '';
                if (img) {
                    img.removeAttribute('src');
                    img.classList.add('fp-hidden');
                }
                if (box) {
                    box.classList.add('fp-cover--empty');
                }
                clearBtn.hidden = true;
                setStatus('');
                fileInput.value = '';
            });
        }
    }

    /* Блок «Карточка статьи»: внутренняя ссылка превращается в карточку
       с обложкой (если есть), заголовком и анонсом. */
    class PostLinkTool {
        static get toolbox() {
            return {
                title: uiText('Карточка статьи', 'Post card'),
                icon: '<svg width="17" height="15" viewBox="0 0 17 15" xmlns="http://www.w3.org/2000/svg"><rect x="1" y="1" width="15" height="13" rx="2" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M5 4.5h7M5 7.5h7M5 10.5h4" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>'
            };
        }

        constructor({ data, config, api }) {
            this.api = api;
            this.config = config || {};
            this.data = this.normalize(data);
        }

        normalize(data) {
            data = data && typeof data === 'object' ? data : {};
            var id = parseInt(data.post_id, 10);

            return {
                post_id: isNaN(id) ? 0 : id,
                url: data.url ? String(data.url) : '',
                title: data.title ? String(data.title) : '',
                excerpt: data.excerpt ? String(data.excerpt) : '',
                image: data.image ? String(data.image) : ''
            };
        }

        endpoint() {
            return this.config.endpoint || '/publish/link-preview';
        }

        render() {
            var wrap = document.createElement('div');
            wrap.className = 'cdx-post-link';

            if (this.data.post_id > 0 && this.data.url && this.data.title) {
                this.renderCard(wrap);
            } else {
                this.renderForm(wrap);
            }

            return wrap;
        }

        renderForm(wrap) {
            var self = this;
            wrap.textContent = '';

            var form = document.createElement('div');
            form.className = 'cdx-post-link-form';

            var input = document.createElement('input');
            input.type = 'text';
            input.className = 'cdx-post-link-input';
            input.value = this.data.url || '';
            input.placeholder = uiText('Вставьте ссылку на статью', 'Paste a post link');
            input.setAttribute('aria-label', uiText('Ссылка на статью', 'Post link'));

            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-sm btn-outline-secondary cdx-post-link-fetch';
            button.textContent = uiText('Показать', 'Show');

            var status = document.createElement('div');
            status.className = 'cdx-post-link-status';
            status.setAttribute('role', 'status');
            status.hidden = true;

            function showStatus(message) {
                status.textContent = message;
                status.hidden = false;
            }

            function load() {
                var value = input.value.trim();
                if (!value) {
                    showStatus(uiText('Вставьте ссылку на статью.', 'Paste a post link.'));
                    input.focus();
                    return;
                }

                status.hidden = true;
                button.disabled = true;
                input.disabled = true;

                fetch(self.endpoint() + '?url=' + encodeURIComponent(value), {
                    method: 'GET',
                    headers: { 'Accept': 'application/json' },
                    credentials: 'same-origin'
                }).then(function (response) {
                    if (!response.ok) {
                        return { ok: false, error: 'http' };
                    }
                    return response.json().catch(function () {
                        return { ok: false, error: 'network' };
                    });
                }).then(function (result) {
                    if (result && result.ok && result.post) {
                        self.data = self.normalize(result.post);
                        self.renderCard(wrap);
                        return;
                    }

                    var error = result && result.error ? result.error : 'network';
                    if (error === 'invalid') {
                        showStatus(uiText('Некорректная ссылка.', 'Invalid link.'));
                    } else if (error === 'not_found') {
                        showStatus(uiText('Статья не найдена. Проверьте ссылку.', 'Post not found. Check the link.'));
                    } else {
                        showStatus(uiText('Не удалось проверить ссылку. Обновите страницу и попробуйте снова.', 'Could not check the link. Reload the page and try again.'));
                    }
                    button.disabled = false;
                    input.disabled = false;
                }).catch(function () {
                    showStatus(uiText('Не удалось загрузить карточку статьи. Попробуйте ещё раз.', 'Could not load the post card. Please try again.'));
                    button.disabled = false;
                    input.disabled = false;
                });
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

        renderCard(wrap) {
            var self = this;
            wrap.textContent = '';

            var card = document.createElement('div');
            card.className = 'cdx-post-link-card';

            if (this.data.image) {
                var image = document.createElement('img');
                image.className = 'cdx-post-link-card__image';
                image.src = this.data.image;
                image.alt = '';
                image.loading = 'lazy';
                image.decoding = 'async';
                image.addEventListener('error', function () {
                    image.remove();
                });
                card.appendChild(image);
            }

            var body = document.createElement('div');
            body.className = 'cdx-post-link-card__body';

            var title = document.createElement('div');
            title.className = 'cdx-post-link-card__title';
            title.textContent = this.data.title;
            body.appendChild(title);

            if (this.data.excerpt) {
                var excerpt = document.createElement('div');
                excerpt.className = 'cdx-post-link-card__excerpt';
                excerpt.textContent = this.data.excerpt;
                body.appendChild(excerpt);
            }

            var url = document.createElement('div');
            url.className = 'cdx-post-link-card__url';
            url.textContent = this.data.url;
            body.appendChild(url);

            card.appendChild(body);

            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'cdx-post-link-remove';
            remove.setAttribute('aria-label', uiText('Удалить карточку', 'Remove card'));
            remove.title = uiText('Удалить карточку', 'Remove card');
            remove.textContent = '×';
            remove.addEventListener('click', function (event) {
                event.preventDefault();
                event.stopPropagation();
                if (self.api && self.api.blocks && typeof self.api.blocks.delete === 'function') {
                    self.api.blocks.delete();
                    return;
                }
                self.data = self.normalize({});
                self.renderForm(wrap);
            });
            card.appendChild(remove);

            wrap.appendChild(card);
        }

        save() {
            if (!this.data.post_id || !this.data.url || !this.data.title) {
                return {};
            }

            return {
                post_id: this.data.post_id,
                url: this.data.url,
                title: this.data.title,
                excerpt: this.data.excerpt,
                image: this.data.image
            };
        }
    }

    function init() {
        initCover();

        if (typeof EditorJS === 'undefined') {
            return;
        }

        var holder = document.getElementById('editorjs');
        var jsonField = document.getElementById('content-json');
        var form = document.getElementById('post-form');
        if (!holder || !jsonField || !form) {
            return;
        }

        var csrfEl = form.querySelector('input[name="csrf"]');
        var token = csrfEl ? csrfEl.value : '';
        var canMedia = holder.dataset.canMedia === '1';
        var uploadUrl = holder.dataset.uploadUrl || '/media/upload';
        var russian = isRussian();
        var styleConfig = window.CspNonce && typeof window.CspNonce.styleConfig === 'function'
            ? window.CspNonce.styleConfig()
            : (holder.dataset.cspNonce ? { nonce: holder.dataset.cspNonce } : undefined);

        var initialData = { time: Date.now(), blocks: [] };
        var initialContent = document.getElementById('initial-content');
        if (initialContent) {
            try {
                var parsed = JSON.parse(initialContent.textContent || '{}');
                if (parsed && Array.isArray(parsed.blocks)) {
                    initialData = parsed;
                }
            } catch (e) {
                /* оставляем пустой редактор */
            }
        }

        var tools = {
            header: {
                class: Header,
                config: { levels: [2, 3, 4], defaultLevel: 2, placeholder: uiText('Заголовок', '') }
            },
            paragraph: {
                class: Paragraph,
                inlineToolbar: true,
                config: { placeholder: uiText('Начните писать…', 'Start writing…') }
            },
            quote: { class: Quote, inlineToolbar: true },
            code: { class: (typeof CodeLangTool !== 'undefined' ? CodeLangTool : CodeTool) },
            checklist: { class: Checklist, inlineToolbar: true },
            table: { class: Table, inlineToolbar: true },
            delimiter: { class: Delimiter }
        };

        var ListBlock = makeListClass();
        if (ListBlock) {
            tools.list = { class: ListBlock, inlineToolbar: true };
        }

        if (canMedia && typeof ImageTool !== 'undefined') {
            tools.image = {
                class: ImageTool,
                config: {
                    uploader: {
                        uploadByFile: function (file) {
                            var fd = new FormData();
                            fd.append('file', file);

                            return fetch(uploadUrl, {
                                method: 'POST',
                                headers: { 'X-CSRF-Token': token },
                                body: fd,
                                credentials: 'same-origin'
                            }).then(function (response) {
                                return response.json();
                            });
                        }
                    }
                }
            };
        }

        // Карточка статьи: внутренняя ссылка превращается в карточку с обложкой.
        var linkPreviewUrl = holder.getAttribute('data-link-preview-url');
        if (linkPreviewUrl) {
            tools.postLink = { class: PostLinkTool, config: { endpoint: linkPreviewUrl } };
        }

        var embedPreviewUrl = holder.getAttribute('data-embed-preview-url');
        if (embedPreviewUrl && typeof EmbedTool !== 'undefined') {
            tools.embed = { class: EmbedTool, config: { endpoint: embedPreviewUrl } };
        }

        var editor = new EditorJS({
            holder: holder,
            minHeight: 80,
            style: styleConfig,
            i18n: { messages: russian ? EDITOR_I18N.messages : {} },
            tools: tools,
            data: initialData,
            onChange: function () {
                editor.save().then(function (saved) {
                    jsonField.value = JSON.stringify(saved);
                }).catch(function () {
                    /* обновим при отправке формы */
                });
            }
        });

        var submitting = false;
        form.addEventListener('submit', function (event) {
            if (submitting) {
                return;
            }

            event.preventDefault();

            editor.save().then(function (saved) {
                jsonField.value = JSON.stringify(saved);
            }).catch(function () {
                /* отправляем то, что уже есть */
            }).then(function () {
                submitting = true;
                var button = document.getElementById('fp-submit');
                if (button) {
                    button.disabled = true;
                    if (button.dataset.saving) {
                        button.textContent = button.dataset.saving;
                    }
                }
                form.submit();
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
