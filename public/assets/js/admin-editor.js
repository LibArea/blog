/* Инициализация EditorJS в админке + загрузка изображений через /admin/media/upload. */
(function () {
    'use strict';

    function isRussianPage() {
        return (document.documentElement.lang || '').toLowerCase().indexOf('ru') === 0;
    }

    function uiText(ru, en) {
        return isRussianPage() ? ru : en;
    }

    function csrfToken() {
        var el = document.querySelector('input[name="csrf"]');
        return el ? el.value : '';
    }

    /* Русские подписи интерфейса Editor.js и подключаемых блоков. */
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
                    'Couldn’t upload image. Please try another.': 'Не удалось загрузить изображение. Попробуйте другое.',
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

    /* Списки из старых версий: элементы хранились как {content: ...}.
       Приводим их к формату EditorjsList v2, иначе блок не отрисовывается. */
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

    class ListBlock extends EditorjsList {
        constructor(args) {
            var data = args && args.data ? args.data : {};
            var items = normalizeListItems(data.items);

            // EditorJS создаёт инструмент с пустыми данными, чтобы проверить
            // обработку вставки. Список с items = [] на этом падает, поэтому
            // подставляем один пустой пункт, а стиль задаём явно.
            if (items.length === 0) {
                items = [{ content: '', meta: {}, items: [] }];
            }

            super(Object.assign({}, args, {
                data: Object.assign({ style: 'unordered' }, data, { items: items })
            }));
        }
    }

    /* Чек-лист отдельным блоком: у списка свой пункт «Чек-лист»,
       поэтому подписываем этот вариант иначе. */
    class ChecklistBlock extends Checklist {
        static get toolbox() {
            return {
                title: uiText('Чек-лист (блок)', 'Checklist (block)'),
                icon: Checklist.toolbox.icon
            };
        }
    }

    /* Блок «Галерея»: несколько изображений из медиатеки. */
    class GalleryTool {
        static get toolbox() {
            return {
                title: uiText('Галерея', 'Gallery'),
                icon: '<svg width="17" height="15" viewBox="0 0 17 15" xmlns="http://www.w3.org/2000/svg"><rect x="1" y="1" width="15" height="13" rx="2" fill="none" stroke="currentColor" stroke-width="1.6"/><circle cx="6" cy="5.5" r="1.4" fill="currentColor"/><path d="M2 12l4-4 3 3 2-2 4 3" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>'
            };
        }

        constructor({ data }) {
            this.data = data && Array.isArray(data.images) ? { images: data.images } : { images: [] };
        }

        render() {
            var self = this;
            var wrap = document.createElement('div');
            wrap.className = 'cdx-gallery';

            var grid = document.createElement('div');
            grid.className = 'cdx-gallery-grid';

            function repaint() {
                grid.textContent = '';
                self.data.images.forEach(function (image) {
                    var figure = document.createElement('figure');
                    figure.className = 'cdx-gallery-item';

                    var img = document.createElement('img');
                    img.src = image.url;
                    img.alt = image.alt || '';
                    img.loading = 'lazy';

                    var remove = document.createElement('button');
                    remove.type = 'button';
                    remove.className = 'cdx-gallery-remove';
                    remove.setAttribute('aria-label', uiText('Убрать', 'Remove'));
                    remove.textContent = '×';
                    remove.addEventListener('click', function () {
                        self.data.images = self.data.images.filter(function (item) {
                            return item !== image;
                        });
                        repaint();
                    });

                    figure.appendChild(img);
                    figure.appendChild(remove);
                    grid.appendChild(figure);
                });
            }

            repaint();

            var pick = document.createElement('button');
            pick.type = 'button';
            pick.className = 'btn btn-sm btn-outline-secondary mt-2';
            pick.textContent = self.data.images.length
                ? uiText('Изменить набор', 'Change selection')
                : uiText('Выбрать изображения', 'Select images');
            pick.addEventListener('click', function () {
                if (!window.MediaPicker) {
                    return;
                }
                window.MediaPicker.open({
                    mode: 'multiple',
                    reset: true,
                    onSelect: function (items) {
                        self.data.images = items.map(function (item) {
                            return { url: item.url, alt: item.alt || '' };
                        });
                        repaint();
                    }
                });
            });

            wrap.appendChild(grid);
            wrap.appendChild(pick);

            return wrap;
        }

        save() {
            return { images: this.data.images };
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
            return this.config.endpoint || '/admin/posts/link-preview';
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
        if (typeof EditorJS === 'undefined') {
            return;
        }

        var holder = document.getElementById('editorjs');
        if (!holder) {
            return;
        }

        var jsonField = document.getElementById('content-json');
        var initialData = { time: Date.now(), blocks: [] };

        var initialContent = document.getElementById('initial-content');
        if (initialContent) {
            try {
                var parsed = JSON.parse(initialContent.textContent || '{}');
                if (parsed && parsed.blocks) {
                    initialData = parsed;
                }
            } catch (e) { /* ignore */ }
        }

        var token = csrfToken();

        // Подписи редактора — на языке страницы: для английской версии
        // оставляем стандартные строки Editor.js.
        var isRussian = (document.documentElement.lang || '').toLowerCase().indexOf('ru') === 0;

        var styleConfig = window.CspNonce && typeof window.CspNonce.styleConfig === 'function'
            ? window.CspNonce.styleConfig()
            : (holder.dataset.cspNonce ? { nonce: holder.dataset.cspNonce } : undefined);

        var linkPreviewUrl = holder.getAttribute('data-link-preview-url') || '/admin/entries/link-preview';
        var embedPreviewUrl = holder.getAttribute('data-embed-preview-url') || '/admin/entries/embed-preview';

        var editorConfig = {
            holder: holder,
            // Стили самого редактора вставляются тегом <style>: нужен nonce из CSP.
            style: styleConfig,
            i18n: { messages: isRussian ? EDITOR_I18N.messages : {} },
            tools: {
                header: { class: Header, config: { levels: [2, 3, 4], defaultLevel: 2, placeholder: isRussian ? 'Заголовок' : '' } },
                paragraph: { class: Paragraph, inlineToolbar: true, config: { placeholder: isRussian ? 'Начните писать…' : '' } },
                list: { class: ListBlock, inlineToolbar: true },
                quote: { class: Quote, inlineToolbar: true },
                code: { class: (typeof CodeLangTool !== 'undefined' ? CodeLangTool : CodeTool) },
                checklist: { class: ChecklistBlock, inlineToolbar: true },
                table: { class: Table, inlineToolbar: true },
                delimiter: { class: Delimiter },
                gallery: { class: GalleryTool },
                postLink: { class: PostLinkTool, config: { endpoint: linkPreviewUrl } }
            },
            data: initialData,
            onChange: function () {
                save();
            }
        };

        if (typeof EmbedTool !== 'undefined') {
            editorConfig.tools.embed = { class: EmbedTool, config: { endpoint: embedPreviewUrl } };
        }

        // Инструменты плагинов: скрипт плагина (хук admin.footer) кладёт классы
        // в window.MyBlogEditorTools = { portfolio: { class: PortfolioTool } }.
        var extraTools = window.MyBlogEditorTools || {};
        Object.keys(extraTools).forEach(function (name) {
            if (!editorConfig.tools[name]) {
                editorConfig.tools[name] = extraTools[name];
            }
        });

        // Подключаем image-tool, если он загружен с CDN.
        if (typeof ImageTool !== 'undefined') {
            editorConfig.tools.image = {
                class: ImageTool,
                config: {
                    uploader: {
                        uploadByFile: function (file) {
                            var fd = new FormData();
                            fd.append('file', file);

                            return fetch('/admin/media/upload', {
                                method: 'POST',
                                headers: { 'X-CSRF-Token': token },
                                body: fd,
                                credentials: 'same-origin'
                            }).then(function (r) {
                                return r.json();
                            });
                        }
                    }
                }
            };
        }

        var editor = new EditorJS(editorConfig);

        function serializeEditor() {
            return Promise.resolve().then(function () {
                return editor.save();
            }).then(function (saved) {
                if (!saved || typeof saved !== 'object' || !Array.isArray(saved.blocks)) {
                    throw new Error('Editor content is not serializable');
                }
                return JSON.stringify(saved);
            });
        }

        function editorErrorMessage() {
            return uiText(
                'Не удалось сериализовать содержимое редактора. Запись не отправлена — сохраните текст и попробуйте снова.',
                'Could not serialize the editor content. The post was not submitted — keep your text and try again.'
            );
        }

        function showEditorError(message) {
            var box = document.getElementById('editor-error');
            var targetForm = document.getElementById('post-form');
            if (!box && targetForm) {
                box = document.createElement('div');
                box.id = 'editor-error';
                box.className = 'alert alert-danger';
                box.setAttribute('role', 'alert');
                targetForm.parentNode.insertBefore(box, targetForm);
            }
            if (!box) {
                return;
            }
            box.textContent = message;
            box.classList.remove('d-none');
            if (typeof box.scrollIntoView === 'function') {
                box.scrollIntoView({ block: 'nearest' });
            }
        }

        function clearEditorError() {
            var box = document.getElementById('editor-error');
            if (box) {
                box.classList.add('d-none');
                box.textContent = '';
            }
        }

        function save() {
            if (!jsonField) {
                return;
            }
            serializeEditor().then(function (json) {
                jsonField.value = json;
                clearEditorError();
                document.dispatchEvent(new CustomEvent('admin:editor-change'));
            }).catch(function () {
                jsonField.value = '';
                showEditorError(editorErrorMessage());
            });
        }

        function collectSpellText(value, out) {
            if (typeof value === 'string') {
                if (value.trim() !== '') {
                    out.push(value);
                }
                return;
            }
            if (Array.isArray(value)) {
                value.forEach(function (item) {
                    collectSpellText(item, out);
                });
                return;
            }
            if (value && typeof value === 'object') {
                Object.keys(value).forEach(function (key) {
                    if (key !== 'url' && key !== 'src' && key !== 'href' && key !== 'link') {
                        collectSpellText(value[key], out);
                    }
                });
            }
        }

        var spellButton = document.getElementById('editor-spellcheck');
        var spellResult = document.getElementById('spellcheck-result');

        function showSpellMessage(text, isError) {
            if (!spellResult) {
                return;
            }
            spellResult.className = 'alert ' + (isError ? 'alert-danger' : 'alert-info') + ' small';
            spellResult.textContent = text;
        }

        function renderSpellResult(data) {
            if (!data || !data.ok) {
                showSpellMessage((data && data.error) || uiText('Не удалось проверить орфографию.', 'Spell check failed.'), true);
                return;
            }
            var errors = Array.isArray(data.errors) ? data.errors : [];
            if (!errors.length) {
                showSpellMessage(uiText('Орфографических ошибок не найдено.', 'No spelling errors found.'), false);
                return;
            }
            spellResult.className = 'alert alert-warning small';
            spellResult.textContent = '';
            var title = document.createElement('div');
            title.className = 'fw-semibold mb-1';
            title.textContent = uiText('Найдено ошибок: ', 'Errors found: ') + errors.length;
            spellResult.appendChild(title);
            var list = document.createElement('ul');
            list.className = 'mb-0 ps-3';
            errors.forEach(function (err) {
                var li = document.createElement('li');
                var word = document.createElement('strong');
                word.textContent = err && err.word ? err.word : '';
                li.appendChild(word);
                var suggestions = err && Array.isArray(err.suggestions) && err.suggestions.length
                    ? ' — ' + err.suggestions.join(', ')
                    : '';
                li.appendChild(document.createTextNode(suggestions));
                list.appendChild(li);
            });
            spellResult.appendChild(list);
        }

        if (spellButton && spellResult) {
            spellButton.addEventListener('click', function () {
                spellButton.disabled = true;
                editor.save().then(function (saved) {
                    var parts = [];
                    (saved.blocks || []).forEach(function (block) {
                        collectSpellText(block && block.data, parts);
                    });
                    var text = parts.join('\n').trim();
                    if (text === '') {
                        showSpellMessage(uiText('Текст пуст — добавьте содержимое для проверки.', 'Nothing to check.'), false);
                        return null;
                    }
                    var editorHolder = document.getElementById('editorjs');
                    var spellcheckUrl = (editorHolder && editorHolder.getAttribute('data-spellcheck-url')) || '/admin/entries/spellcheck';
                    return fetch(spellcheckUrl, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-Token': token,
                            'Content-Type': 'application/x-www-form-urlencoded; charset=utf-8'
                        },
                        body: 'text=' + encodeURIComponent(text),
                        credentials: 'same-origin'
                    }).then(function (response) {
                        return response.json();
                    }).then(function (data) {
                        renderSpellResult(data);
                    });
                }).catch(function () {
                    showSpellMessage(uiText('Не удалось проверить орфографию.', 'Spell check failed.'), true);
                }).then(function () {
                    spellButton.disabled = false;
                });
            });
        }

        var form = document.getElementById('post-form');
        var submitting = false;

        if (form) {
            // editor.save() асинхронный: без preventDefault форма уходила
            // раньше, чем скрытое поле получало тело поста. При сбое
            // сериализации форму не отправляем, чтобы не записать устаревший JSON.
            form.addEventListener('submit', function (event) {
                if (event.defaultPrevented || submitting || !jsonField) {
                    return;
                }

                event.preventDefault();

                serializeEditor().then(function (json) {
                    jsonField.value = json;
                    clearEditorError();
                    submitting = true;
                    form.submit();
                }).catch(function () {
                    jsonField.value = '';
                    showEditorError(editorErrorMessage());
                });
            });
        }

        var insertMedia = document.getElementById('editor-insert-media');
        if (insertMedia && window.MediaPicker) {
            insertMedia.addEventListener('click', function () {
                window.MediaPicker.open({
                    mode: 'single',
                    reset: true,
                    onSelect: function (items) {
                        var item = items && items[0];
                        if (!item) {
                            return;
                        }
                        editor.blocks.insert('image', {
                            file: { url: item.url },
                            caption: item.alt || ''
                        });
                    }
                });
            });
        }

        var insertGallery = document.getElementById('editor-insert-gallery');
        if (insertGallery && window.MediaPicker) {
            insertGallery.addEventListener('click', function () {
                window.MediaPicker.open({
                    mode: 'multiple',
                    reset: true,
                    onSelect: function (items) {
                        if (!items || !items.length) {
                            return;
                        }
                        editor.blocks.insert('gallery', {
                            images: items.map(function (item) {
                                return { url: item.url, alt: item.alt || '' };
                            })
                        });
                    }
                });
            });
        }
        initAutosave(editor, form, jsonField, token);
        initAutosaveBanner(editor);
    }

    /* Периодическое автосохранение черновика (только для существующего поста). */
    function initAutosave(editor, form, jsonField, token) {
        if (!form) {
            return;
        }

        var url = form.getAttribute('data-autosave-url') || '';
        if (!url) {
            return;
        }

        var statusEl = document.getElementById('autosave-status');
        var busy = false;
        var lastSent = '';
        var lastSuccess = '';
        // Если открыт баннер восстановления, не пишем черновик до решения редактора.
        var waitingDecision = !!document.getElementById('autosave-banner');

        function setStatus(text) {
            if (!statusEl) {
                return;
            }
            statusEl.textContent = text;
            statusEl.classList.remove('d-none');
        }

        function payloadOf(saved, title, excerpt) {
            // Editor.js добавляет новое время и id блоков при каждом save():
            // их не сравниваем, иначе автосохранение уходило бы без правок.
            var blocks = saved && Array.isArray(saved.blocks) ? saved.blocks : [];
            var normalized = blocks.map(function (block) {
                if (!block || typeof block !== 'object') {
                    return block;
                }
                var copy = {};
                Object.keys(block).forEach(function (key) {
                    if (key !== 'id') {
                        copy[key] = block[key];
                    }
                });
                return copy;
            });
            var version = saved && saved.version ? saved.version : '';
            return title + "\n" + excerpt + "\n" + JSON.stringify({ blocks: normalized, version: version });
        }

        function initialInputs() {
            var initialEl = document.getElementById('initial-content');
            var data = null;
            try {
                data = JSON.parse((initialEl && initialEl.textContent) || 'null');
            } catch (e) {
                data = null;
            }
            if (!data || !Array.isArray(data.blocks)) {
                return '';
            }
            return payloadOf(
                data,
                (document.getElementById('title') || {}).value || '',
                (document.getElementById('excerpt') || {}).value || ''
            );
        }

        lastSent = initialInputs();

        if (waitingDecision) {
            ['autosave-apply', 'autosave-dismiss'].forEach(function (id) {
                var button = document.getElementById(id);
                if (button) {
                    button.addEventListener('click', function () {
                        waitingDecision = false;
                    });
                }
            });
        }

        function collect() {
            return editor.save().then(function (saved) {
                if (!saved || typeof saved !== 'object' || !Array.isArray(saved.blocks)) {
                    throw new Error('Editor content is not serializable');
                }
                if (jsonField) {
                    jsonField.value = JSON.stringify(saved);
                }
                return saved;
            });
        }

        function saveDraft() {
            if (busy || waitingDecision) {
                return;
            }
            busy = true;

            collect().then(function (saved) {
                // Пустое тело не отправляем: иначе черновик перекроет пост без блоков.
                if (!saved || !saved.blocks || saved.blocks.length === 0) {
                    setStatus('Автосохранение пропущено: тело пустое');
                    return null;
                }

                var json = JSON.stringify(saved);
                var title = (document.getElementById('title') || {}).value || '';
                var excerpt = (document.getElementById('excerpt') || {}).value || '';
                var payload = payloadOf(saved, title, excerpt);

                // Ничего не изменилось с прошлой отправки — не шумим запросами.
                if (payload === lastSent) {
                    return null;
                }

                var fd = new FormData();
                fd.append('csrf', token);
                fd.append('title', title);
                fd.append('excerpt', excerpt);
                fd.append('content_json', json);

                return fetch(url, {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': token },
                    body: fd,
                    credentials: 'same-origin'
                }).then(function (response) {
                    return response.json().catch(function () {
                        return null;
                    }).then(function (data) {
                        return { ok: response.ok, status: response.status, data: data };
                    });
                }).then(function (result) {
                    var data = result.data;
                    if (result.ok && data && data.ok) {
                        lastSent = payload;
                        lastSuccess = data.saved_at || '';
                        setStatus('Автосохранение: ' + lastSuccess);
                    } else {
                        var message = data && data.message
                            ? data.message
                            : 'ошибка сервера (' + result.status + ')';
                        setStatus('Автосохранение не удалось: ' + message
                            + (lastSuccess ? ' Последнее успешное: ' + lastSuccess : ''));
                    }
                    return data;
                });
            }).catch(function () {
                setStatus('Автосохранение не удалось: нет связи с сервером'
                    + (lastSuccess ? ' Последнее успешное: ' + lastSuccess : ''));
            }).then(function () {
                busy = false;
            });
        }

        var timer = window.setInterval(saveDraft, 30000);

        window.addEventListener('beforeunload', function () {
            window.clearInterval(timer);
        });
    }

    /* Баннер «есть несохранённая версия»: показать её в редакторе или скрыть. */
    function initAutosaveBanner(editor) {
        var banner = document.getElementById('autosave-banner');
        if (!banner) {
            return;
        }

        var apply = document.getElementById('autosave-apply');
        var dismiss = document.getElementById('autosave-dismiss');
        var data = document.getElementById('autosave-data');

        if (dismiss) {
            dismiss.addEventListener('click', function () {
                banner.remove();
            });
        }

        if (apply && data) {
            apply.addEventListener('click', function () {
                var parsed = null;
                try {
                    parsed = JSON.parse(data.textContent || 'null');
                } catch (e) {
                    parsed = null;
                }
                if (!parsed || !parsed.blocks) {
                    return;
                }

                var titleField = document.getElementById('title');
                var excerptField = document.getElementById('excerpt');
                if (titleField && data.dataset.title !== undefined) {
                    titleField.value = data.dataset.title;
                }
                if (excerptField && data.dataset.excerpt !== undefined) {
                    excerptField.value = data.dataset.excerpt;
                }

                var render = editor.render ? editor.render(parsed) : editor.blocks.render(parsed);
                Promise.resolve(render).then(function () {
                    banner.remove();
                });
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();