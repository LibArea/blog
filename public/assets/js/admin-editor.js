/* Инициализация EditorJS в админке + загрузка изображений через /admin/media/upload. */
(function () {
    'use strict';

    function csrfToken() {
        var el = document.querySelector('input[name="csrf"]');
        return el ? el.value : '';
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
                delimiter: { class: Delimiter }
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