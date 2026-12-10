<?php

declare(strict_types=1);

/*
 * Возможности (capabilities) ролей.
 *
 * Карта «роль → список прав», которую редактируют в коде. Роли фиксированы
 * (см. App\Models\User::ROLES), набора прав в БД и UI нет — это намеренно:
 * для блога достаточно трёх-четырёх предзаданных ролей.
 *
 * Правда о правах:
 *   - `editor` — ведёт контент (посты, медиа, теги/категории, комментарии),
 *     но НЕ трогает настройки, пользователей и системные разделы;
 *   - `moderator` — только модерация комментариев (как было раньше);
 *   - `admin` — всё. Наследует все права автоматически.
 *
 * Проверка: Gate::allows($userId, $cap). Доступ к маршрутам `/admin/*`
 * фильтрует AdminMiddleware (см. app/Middlewares/AdminMiddleware.php).
 *
 * Список возможностей (добавляйте по мере появления точек расширения):
 *   comment.moderate   — модерация и правка комментариев
 *   comment.view_deleted — просмотр корзины удалённых комментариев
 *   post.edit          — управление постами (создание, правка, публикация)
 *   media.manage       — медиатека (загрузка, удаление, alt)
 *   taxonomy.manage    — категории и теги
 *   user.manage        — пользователи (роли, баны, удаление)
 *   settings.manage    — настройки сайта
 *   system.manage      — статус, бэкапы, чистка кэша, обслуживание
 *   page.manage        — статические страницы
 *   menu.manage        — меню сайта
 *   webmention.moderate — модерация webmention
 *   message.manage     — обращения из формы контакта
 *   theme.manage       — темы и оформление
 *   plugin.manage      — плагины
 *   audit.view         — журнал действий
 *   import.run         — импорт
 *   export.run         — экспорт
 */

return [

    'user' => [
        // Базовая роль: никаких административных прав.
    ],

    'moderator' => [
        'comment.moderate',
    ],

    'editor' => [
        'comment.moderate',
        'post.edit',
        'media.manage',
        'taxonomy.manage',
        'page.manage',
        'menu.manage',
    ],

    'admin' => [
        'comment.moderate',
        'comment.view_deleted',
        'post.edit',
        'media.manage',
        'taxonomy.manage',
        'page.manage',
        'menu.manage',
        'webmention.moderate',
        'message.manage',
        'user.manage',
        'theme.manage',
        'plugin.manage',
        'settings.manage',
        'system.manage',
        'audit.view',
        'import.run',
        'export.run',
    ],

];