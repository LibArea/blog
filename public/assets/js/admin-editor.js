/* Инициализация EditorJS в админке + загрузка изображений через /admin/media/upload. */
(function () {
    'use strict';

    function csrfToken() {
        var el = document.querySelector('input[name="csrf"]');
        return el ? el.value : '';
    }

    /* Блок «Галерея»: несколько изображений из медиатеки. */
    class GalleryTool {
        static get toolbox() {
            return {
                title: 'Галерея',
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
                    remove.setAttribute('aria-label', 'Убрать');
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
            pick.textContent = self.data.images.length ? 'Изменить набор' : 'Выбрать изображения';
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

        var editorConfig = {
            holder: holder,
            tools: {
                header: { class: Header, config: { levels: [2, 3, 4], defaultLevel: 2 } },
                paragraph: { class: Paragraph, inlineToolbar: true },
                list: { class: EditorjsList, inlineToolbar: true },
                quote: { class: Quote, inlineToolbar: true },
                code: { class: CodeTool },
                checklist: { class: Checklist, inlineToolbar: true },
                table: { class: Table, inlineToolbar: true },
                delimiter: { class: Delimiter },
                gallery: { class: GalleryTool }
            },
            data: initialData,
            onChange: function () {
                save();
            }
        };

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

        function save() {
            if (!jsonField) {
                return;
            }
            editor.save().then(function (saved) {
                jsonField.value = JSON.stringify(saved);
            }).catch(function () { /* ignore */ });
        }

        var form = document.getElementById('post-form');
        var submitting = false;

        if (form) {
            // editor.save() асинхронный: без preventDefault форма уходила
            // раньше, чем скрытое поле получало тело поста.
            form.addEventListener('submit', function (event) {
                if (submitting || !jsonField) {
                    return;
                }

                event.preventDefault();

                editor.save().then(function (saved) {
                    jsonField.value = JSON.stringify(saved);
                }).catch(function () {
                    /* ignore */
                }).then(function () {
                    submitting = true;
                    form.submit();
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

        function setStatus(text) {
            if (!statusEl) {
                return;
            }
            statusEl.textContent = text;
            statusEl.classList.remove('d-none');
        }

        function collect() {
            return editor.save().then(function (saved) {
                if (jsonField) {
                    jsonField.value = JSON.stringify(saved);
                }
                return saved;
            });
        }

        function saveDraft() {
            if (busy) {
                return;
            }
            busy = true;

            collect().then(function (saved) {
                // Пустое тело не отправляем: иначе черновик перекроет пост без блоков.
                if (!saved || !saved.blocks || saved.blocks.length === 0) {
                    setStatus('Автосохранение пропущено: тело пустое');
                    return null;
                }

                var fd = new FormData();
                fd.append('csrf', token);
                fd.append('title', (document.getElementById('title') || {}).value || '');
                fd.append('excerpt', (document.getElementById('excerpt') || {}).value || '');
                fd.append('content_json', JSON.stringify(saved));

                return fetch(url, {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': token },
                    body: fd,
                    credentials: 'same-origin'
                });
            }).then(function (response) {
                return response ? response.json() : null;
            }).then(function (data) {
                if (data && data.ok) {
                    setStatus('Автосохранение: ' + data.saved_at);
                }
            }).catch(function () {
                setStatus('Автосохранение не удалось');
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