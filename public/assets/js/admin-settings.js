/* Показ/скрытие поля пароля доступа на вкладке «Доступ» настроек.
   Поле [data-site-password-field] видно только когда режим доступа = password.
   Подключается admin/settings через {% block scripts %}. */
(function () {
    const select = document.querySelector('select[name="site_access_mode"]');
    const field = document.querySelector('[data-site-password-field]');
    if (!select || !field) return;

    const toggle = function () {
        field.hidden = select.value !== 'password';
    };

    select.addEventListener('change', toggle);
    toggle();
})();