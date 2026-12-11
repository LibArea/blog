/* Переключение видимости пароля: кнопка-«глазок» рядом с полем.
   Инициализируется по data-password-toggle; кнопка ищет поле внутри .input-group. */
(function () {
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-password-toggle]');
        if (!btn) return;

        var group = btn.closest('.input-group');
        var input = group && group.querySelector('input[type="password"], input[type="text"]');
        if (!input) return;

        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        btn.setAttribute('aria-label', show ? 'Скрыть пароль' : 'Показать пароль');

        // Меняем иконку: залитая / перечёркнутая.
        var icon = btn.querySelector('.pwt-eye');
        if (icon) {
            icon.setAttribute('data-state', show ? 'open' : 'closed');
        }
    });
})();