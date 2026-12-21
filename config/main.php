<?php

declare(strict_types=1);

if (file_exists(__DIR__ . '/main-local.php')) {
    return (require __DIR__ . '/main-local.php');
}

/*
 * Сессия стартует только там, где она действительно нужна:
 *   - браузер уже прислал cookie сессии (посетитель авторизован);
 *   - запрос не GET (формы и CSRF-проверки).
 *
 * Анонимный GET не получает PHPSESSID: страницу можно кэшировать и она
 * не блокирует файл сессии. Страницы с формами (вход, статья с комментариями)
 * запускают сессию сами — см. App\Services\Session\FrontSession.
 */
$sessionCookieName = (string) (ini_get('session.name') ?: 'PHPSESSID');
$hasSessionCookie = !empty($_COOKIE[$sessionCookieName]) || !empty($_COOKIE['PHPSESSID']);
$needsSession = $hasSessionCookie || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET';

/*
 * «Запомнить меня».
 *
 * Долгоживущая cookie сессии сама по себе не помогает: сервер хранит данные
 * сессии в файле и удаляет их по session.gc_maxlifetime (по умолчанию 24 минуты
 * простоя). Пользователь возвращался через полчаса — cookie на месте, сессии
 * уже нет, и его выбрасывало на форму входа.
 *
 * Флаг mts_remember ставится при входе с галочкой и живёт столько же, сколько
 * cookie. Пока он есть, поднимаем время жизни сессии до срока cookie — на всех
 * запросах, а не только на том, где пользователь входил.
 */
$rememberLifetime = class_exists(\App\Services\Auth\AuthService::class)
    ? \App\Services\Auth\AuthService::REMEMBER_SECONDS
    : 2592000;
$rememberSession = !empty($_COOKIE['mts_remember']);
if ($rememberSession) {
    ini_set('session.gc_maxlifetime', (string) $rememberLifetime);
}

// HTTPS с учётом доверенного обратного прокси (X-Forwarded-Proto).
$secureRequest = class_exists(\App\Services\Security\SessionPolicy::class)
    ? \App\Services\Security\SessionPolicy::isSecureRequest($_SERVER)
    : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443);


/*
 * This file contains user settings that can be overridden in modules when creating
 * a similar /modules/{module_name}/config/main.php file.
 * Here and in other custom files (see `custom.setting.files`) the substitution
 * of values from other configurations of the form {%custom.key%} is supported.
 * Required values are marked with an '*'.
 *
 * В этом файле находятся пользовательские настройки, которые можно переопределить в модулях
 * при создании аналогичного файла /modules/{module_name}/config/main.php.
 * Здесь и в других пользовательских файлах (см. `custom.setting.files`)
 * поддерживается подстановка значения из других конфигураций вида {%custom.key%}.
 * Обязательные значения отмечены знаком '*'.
 */

return [
    /*
    │-----------------------------------------------------------------------------
    │ Default language (if not defined)
    │-----------------------------------------------------------------------------
    │
    │ If the language is not defined, it is assigned from this parameter.
    │ If the current value is not supported, then another implementation-specific
    │ value will be used. Therefore, in order to avoid discrepancies,
    │ it is recommended that all implementations have one common
    │ ('en' - English or 'ru' - Russian).
    │ Default: 'en'
    │
    │
    │-----------------------------------------------------------------------------
    │ Язык по умолчанию (если не определён)
    │-----------------------------------------------------------------------------
    │
    │ В случае, если язык не определён, он назначается из этого параметра.
    │ Если текущее значение не поддерживается, то будет использовано иное из
    │ конкретной реализации. Поэтому, во избежание расхождений, рекомендуется
    │ во всех реализациях иметь один общий ('en' - английский или 'ru' - русский).
    │ Изначально: 'en'
    │
    */
    'default.lang' => 'en',

    /*
    │-----------------------------------------------------------------------------
    │ List of allowed languages
    │-----------------------------------------------------------------------------
    │
    │ Restricting the use of certain languages from the available list.
    │ This list is assumed to be present in all implementations.
    │ Default: ['en', 'ru', 'de', 'es', 'zh']
    │
    │
    │-----------------------------------------------------------------------------
    │ Список допустимых языков
    │-----------------------------------------------------------------------------
    │
    │ Ограничение на использование определённых языков из доступного списка.
    │ Подразумевается, что этот список присутствует во всех реализациях.
    │ Изначально: ['en', 'ru', 'de', 'es', 'zh']
    │
    */
    'allowed.languages' => ['en', 'ru', 'de', 'es', 'zh'],

    /*
    │-----------------------------------------------------------------------------
    │ Default session initialization *
    │-----------------------------------------------------------------------------
    │
    │ If the project does not use sessions, then in this case you can not activate
    │ them when loading the framework.
    │ In this case, you can selectively (manually) use their initialization.
    │ The plain(...) method in a route overrides this parameter.
    │ Default: true
    │
    │
    │-----------------------------------------------------------------------------
    │ Инициализация сессий по умолчанию *
    │-----------------------------------------------------------------------------
    │
    │ Если в проекте не используются сессии, то в этом случае можно их не
    │ активировать при загрузке фреймворка.
    │ При этом можно выборочно (вручную) использовать их инициализацию.
    │ Метод plain(...) в маршруте переопределяет этот параметр.
    │ Изначально: true
    │
    */
    'session.enabled' => $needsSession,

    /*
    ┌-----------------------------------------------------------------------------
    │ Политика безопасности cookie сессии MyBlog
    └-----------------------------------------------------------------------------
    │ httponly  — cookie недоступна JS (защита от XSS)
    │ samesite  — Lax защищает от CSRF
    │ secure    — только по HTTPS (включено в production, выключено на localhost)
    */
    'session.options' => [
        // С «Запомнить меня» cookie сессии живёт столько же, сколько серверная.
        'lifetime' => $rememberSession ? $rememberLifetime : 0,
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => $secureRequest,
        'path' => '/',
    ],

    /*
    │-----------------------------------------------------------------------------
    │ Logging database queries
    │-----------------------------------------------------------------------------
    │
    │ Database queries are saved according to the current logging method.
    │ Default: false
    │
    │
    │-----------------------------------------------------------------------------
    │ Выводить в логи запросы к базе данных
    │-----------------------------------------------------------------------------
    │
    │ Запросы к базам данных сохраняются согласно текущему способу логирования.
    │ Изначально: false
    │
    */
    'db.log.enabled' => false,

    /*
     * If you need to add your own settings, you can assign them here.
     * In the future, they will be available from the setting(...) function or
     * Hleb\Static\Settings::getParam('main', ...) by setting name.
     *
     * Если необходимо добавить собственные настройки, то их можно назначить здесь.
     * В дальнейшем они будут доступны из функции setting(...) или
     * Hleb\Static\Settings::getParam('main', ...) по названию настройки.
     */

     //...//
];
