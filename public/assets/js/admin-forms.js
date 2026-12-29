/*
 * Админка: предупреждение о несохранённых изменениях и переключатель языка.
 *
 * Переключатель языка только открывает существующий перевод; если перевода нет,
 * возвращает выбор и подсказывает создать его явной кнопкой в блоке «Переводы».
 */
(function () {
    'use strict';

    var forms = Array.prototype.slice.call(document.querySelectorAll('form[data-unsaved-guard]'));
    var dirty = false;
    var submitting = false;

    function markDirty() {
        dirty = true;
    }

    function confirmLeaveMessage() {
        var select = document.querySelector('select[data-locale-switcher]');
        return select ? (select.dataset.confirmLeave || '') : '';
    }

    forms.forEach(function (form) {
        form.addEventListener('input', markDirty);
        form.addEventListener('change', markDirty);
    });

    document.addEventListener('admin:editor-change', markDirty);

    document.addEventListener('submit', function (event) {
        if (event.defaultPrevented) {
            return;
        }
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        if (dirty && !form.hasAttribute('data-unsaved-guard') && !submitting) {
            var question = confirmLeaveMessage();
            if (question !== '' && !window.confirm(question)) {
                event.preventDefault();
                return;
            }
        }
        submitting = true;
    });

    window.addEventListener('beforeunload', function (event) {
        if (!dirty || submitting) {
            return;
        }
        event.preventDefault();
        event.returnValue = '';
        return '';
    });

    document.querySelectorAll('input[type="checkbox"][data-materials-count]').forEach(function (box) {
        box.addEventListener('change', function () {
            var count = parseInt(this.dataset.materialsCount || '0', 10);
            if (this.checked || !(count > 0)) {
                return;
            }
            var question = this.dataset.disableConfirm || '';
            if (question !== '' && !window.confirm(question)) {
                this.checked = true;
            }
        });
    });

    document.querySelectorAll('select[data-locale-switcher]').forEach(function (select) {
        select.addEventListener('change', function () {
            var option = this.options[this.selectedIndex];
            var editUrl = option ? (option.dataset.editUrl || '') : '';
            var current = this.dataset.current || '';

            if (editUrl) {
                if (dirty) {
                    var question = this.dataset.confirmLeave || '';
                    if (question !== '' && !window.confirm(question)) {
                        this.value = current;
                        return;
                    }
                    submitting = true;
                }
                window.location.href = editUrl;
                return;
            }

            this.value = current;
            var message = this.dataset.missingTranslation || '';
            if (message !== '') {
                window.alert(message);
            }
            var card = document.getElementById('translations');
            if (card) {
                card.scrollIntoView({ behavior: 'smooth', block: 'center' });
                card.classList.add('border-primary');
                window.setTimeout(function () {
                    card.classList.remove('border-primary');
                }, 1800);
            }
        });
    });
})();
