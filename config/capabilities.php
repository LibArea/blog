<?php

declare(strict_types=1);

/*
 * Возможности (capabilities) ролей.
 *
 * Карта «базовая роль → список прав по умолчанию». Базовые роли фиксированы
 * (см. App\Models\User::ROLES), но администратор может создавать свои роли
 * в админке: они хранятся в настройке `roles.custom` (slug, название и набор
 * capabilities) через App\Services\Security\RoleRegistry, до 30 ролей.
 * Набор прав у роли глобальный (на весь сайт), без привязки к разделам.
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
 *   content.create     — создать и вести свои записи; без него — только чтение
 *                        (чужое требует права типа).
 *   content.edit       — контент типа по умолчанию: создание, правка, публикация.
 *                        Тип может объявить своё право (`capability` в описании),
 *                        тогда его раздел и записи закрыты им; право должно быть
 *                        объявлено здесь и выдано роли.
 *   page.manage        — создание и ведение страниц сайта (документация); по умолчанию только у admin.
 *   media.manage       — полная медиатека (все файлы, загрузка, удаление, alt)
 *   media.upload       — загрузка своих изображений и выбор только своих файлов
 *   taxonomy.manage    — категории и теги
 *   user.manage        — пользователи (роли, баны, удаление)
 *   settings.manage    — настройки сайта
 *   system.manage      — статус, бэкапы, чистка кэша, обслуживание
 *   menu.manage        — меню сайта
 *   webmention.moderate — модерация webmention
 *   message.manage     — обращения из формы контакта
 *   payment.manage     — заказы и платежи (просмотр, возвраты, настройки оплаты)
 *   theme.manage       — темы и оформление
 *   plugin.manage      — плагины
 *   audit.view         — журнал действий
 *   import.run         — импорт
 */

/*
 * Права content.create и content.edit для ролей user, moderator и editor можно
 * переключать в админке: «Пользователи» → «Права ролей». Переключатели хранятся
 * в настройке roles.capability_overrides и перекрывают этот файл. Администратор
 * всегда имеет все права, его переключать нельзя.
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
        'content.create',
        'content.edit',
        'media.manage',
        'media.upload',
        'taxonomy.manage',
        'menu.manage',
    ],

    'admin' => [
        'comment.moderate',
        'comment.view_deleted',
        'content.create',
        'content.edit',
        'page.manage',
        'media.manage',
        'media.upload',
        'taxonomy.manage',
        'menu.manage',
        'webmention.moderate',
        'message.manage',
        'payment.manage',
        'user.manage',
        'theme.manage',
        'plugin.manage',
        'settings.manage',
        'system.manage',
        'audit.view',
        'import.run',
    ],

];
