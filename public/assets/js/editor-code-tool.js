/* Блок «Код» для EditorJS: textarea + выбор языка подсветки.
   Общий класс для админки (admin-editor.js) и редактора frontend-posts (publish.js):
   если файл не подключён, редакторы используют стоковый CodeTool. */
(function () {
    'use strict';

    function isRussian() {
        return (document.documentElement.lang || '').toLowerCase().indexOf('ru') === 0;
    }

    function uiText(ru, en) {
        return isRussian() ? ru : en;
    }

    var LANGUAGES = [
        ['', 'Auto'],
        ['bash', 'Bash / Shell'],
        ['c', 'C'],
        ['cpp', 'C++'],
        ['csharp', 'C#'],
        ['css', 'CSS'],
        ['diff', 'Diff'],
        ['dockerfile', 'Dockerfile'],
        ['go', 'Go'],
        ['html', 'HTML / XML'],
        ['java', 'Java'],
        ['javascript', 'JavaScript'],
        ['json', 'JSON'],
        ['kotlin', 'Kotlin'],
        ['markdown', 'Markdown'],
        ['php', 'PHP'],
        ['plaintext', 'Text'],
        ['python', 'Python'],
        ['ruby', 'Ruby'],
        ['rust', 'Rust'],
        ['sql', 'SQL'],
        ['typescript', 'TypeScript'],
        ['yaml', 'YAML']
    ];

    class CodeLangTool {
        static get isReadOnlySupported() {
            return true;
        }

        static get enableLineBreaks() {
            return true;
        }

        static get toolbox() {
            return {
                icon: '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" viewBox="0 0 24 24"><path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 8L5 12L9 16"/><path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 8L19 12L15 16"/></svg>',
                title: uiText('Код', 'Code')
            };
        }

        constructor({ data, config, api, readOnly }) {
            this.api = api;
            this.readOnly = !!readOnly;
            this.config = config || {};
            this.nodes = { holder: null, select: null, textarea: null };
            this.data = {
                code: data && typeof data.code === 'string' ? data.code : '',
                language: data && typeof data.language === 'string' ? data.language : ''
            };
            this.nodes.holder = this.drawView();
        }

        static get pasteConfig() {
            return { tags: ['pre'] };
        }

        static get sanitize() {
            return { code: true, language: true };
        }

        onPaste(event) {
            if (event.type === 'tag' && event.detail && event.detail.data) {
                this.data = {
                    code: event.detail.data.textContent || '',
                    language: this.data.language
                };
                if (this.nodes.textarea) {
                    this.nodes.textarea.value = this.data.code;
                }
            }
        }

        get data() {
            return {
                code: this.nodes.textarea ? this.nodes.textarea.value : this._data.code,
                language: this.nodes.select ? this.nodes.select.value : this._data.language
            };
        }

        set data(value) {
            this._data = {
                code: value && typeof value.code === 'string' ? value.code : '',
                language: value && typeof value.language === 'string' ? value.language : ''
            };
            if (this.nodes && this.nodes.textarea) {
                this.nodes.textarea.value = this._data.code;
            }
            if (this.nodes && this.nodes.select) {
                this.nodes.select.value = this._data.language;
            }
        }

        drawView() {
            var holder = document.createElement('div');
            holder.classList.add(this.api.styles.block, 'ce-code', 'code-lang-tool');

            var select = document.createElement('select');
            select.className = 'ce-code__lang';
            select.setAttribute('aria-label', uiText('Язык программирования', 'Programming language'));
            select.disabled = this.readOnly;

            var known = false;
            for (var i = 0; i < LANGUAGES.length; i++) {
                var option = document.createElement('option');
                option.value = LANGUAGES[i][0];
                option.textContent = LANGUAGES[i][0] === ''
                    ? uiText('Авто (обычный текст)', 'Auto (plain text)')
                    : LANGUAGES[i][1];
                if (LANGUAGES[i][0] === this._data.language) {
                    known = true;
                }
                select.appendChild(option);
            }

            if (!known && this._data.language) {
                var extra = document.createElement('option');
                extra.value = this._data.language;
                extra.textContent = this._data.language;
                select.appendChild(extra);
            }
            select.value = this._data.language;

            var textarea = document.createElement('textarea');
            textarea.classList.add('ce-code__textarea', this.api.styles.input);
            textarea.value = this._data.code;
            textarea.placeholder = uiText('Введите код', 'Enter code');
            textarea.disabled = this.readOnly;

            textarea.addEventListener('keydown', function (event) {
                if (event.code !== 'Tab') {
                    return;
                }
                event.preventDefault();
                event.stopPropagation();

                var start = textarea.selectionStart;
                var end = textarea.selectionEnd;
                var value = textarea.value;
                var indent = '  ';

                if (event.shiftKey) {
                    var lineStart = value.lastIndexOf('\n', start - 1) + 1;
                    if (value.substr(lineStart, indent.length) === indent) {
                        textarea.value = value.substring(0, lineStart) + value.substring(lineStart + indent.length);
                        textarea.selectionStart = textarea.selectionEnd = Math.max(lineStart, start - indent.length);
                    }
                    return;
                }

                textarea.value = value.substring(0, start) + indent + value.substring(end);
                textarea.selectionStart = textarea.selectionEnd = start + indent.length;
            });

            holder.appendChild(select);
            holder.appendChild(textarea);

            this.nodes.select = select;
            this.nodes.textarea = textarea;

            return holder;
        }

        render() {
            return this.nodes.holder;
        }

        save() {
            return {
                code: this.nodes.textarea ? this.nodes.textarea.value : '',
                language: this.nodes.select ? this.nodes.select.value : ''
            };
        }
    }

    window.CodeLangTool = CodeLangTool;
})();
