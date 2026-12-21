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
            code: { class: CodeTool },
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
