<?php

declare(strict_types=1);

namespace App\Services\Hooks;

/**
 * Имена хуков (Hook API) и их аргументы.
 *
 * Строки остаются допустимыми ради совместимости плагинов, но в ядре и штатных
 * плагинах используются эти константы — опечатка в имени хука становится
 * ошибкой на этапе разбора, а не молчаливым «хук никого не нашёл».
 *
 * Ниже для каждого хука указаны аргументы, которые получает обработчик.
 */
final class Hooks
{
    // ---------------------------------------------------------------- Действия

    /** Конец <head> публичных страниц. Аргументов нет. */
    public const HEAD_END = 'head.end';

    /** Начало публичной шапки сайта. Аргументов нет. */
    public const HEADER_START = 'header.start';

    /** Область действий в публичной шапке (рядом с кнопками входа/профиля). Аргументов нет. */
    public const HEADER_ACTIONS = 'header.actions';

    /** Конец публичной шапки сайта. Аргументов нет. */
    public const HEADER_END = 'header.end';

    /** Конец подвала публичных страниц. Аргументов нет. */
    public const FOOTER_END = 'footer.end';

    /** Начало подвала публичных страниц. Аргументов нет. */
    public const FOOTER_BEFORE = 'footer.before';

    /** Внутри блока ссылок подвала публичных тем. Аргументов нет. */
    public const FOOTER_LINKS = 'footer.links';

    /** Плагин включён: (string $slug, array $manifest). */
    public const PLUGIN_ACTIVATED = 'plugin.activated';

    /** Плагин выключен: (string $slug, array $manifest). */
    public const PLUGIN_DEACTIVATED = 'plugin.deactivated';

    /** После сохранения записи: (int $id, array $data, bool $isNew). */
    public const ENTRY_SAVED = 'entry.saved';

    /** После создания комментария: (int $postId, string $content). */
    public const COMMENT_CREATED = 'comment.created';

    /**
     * Реакция переключена: (string $type, int $targetId, string $kind, bool $active,
     * ?int $userId, string $actorKey, string $action, ?string $previousKind).
     * $action — added, removed или changed; $previousKind — прежний вид при смене.
     */
    public const REACTION_TOGGLED = 'reaction.toggled';

    /** Конец <head> админки. Аргументов нет. */
    public const ADMIN_HEAD = 'admin.head';

    /** Подвал админки, перед скриптами. Аргументов нет. */
    public const ADMIN_FOOTER = 'admin.footer';

    /** Панель редактора записи: (array $post|null). */
    public const ADMIN_ENTRY_EDIT_TOOLBAR = 'admin.entry_edit.toolbar';

    /** Действия в строке плагина в списке: (string $slug). */
    public const ADMIN_PLUGINS_CARD_ACTIONS = 'admin.plugins.card_actions';

    /** Конец списка записей на главной админки. Аргументов нет. */
    public const ADMIN_DASHBOARD_AFTER = 'admin.dashboard.after';

    /** Конец меню админки. Аргументов нет. */
    public const ADMIN_NAV_END = 'admin.nav.end';

    /** Форма записи, после карточки SEO: (array $post|null). */
    public const ADMIN_ENTRY_EDIT_BOX = 'admin.entry_edit.box';

    /** После загрузки файла в медиатеку: (int $id, array $image). */
    public const MEDIA_UPLOADED = 'media.uploaded';

    /** Файл удалён из медиатеки: (int $id, string $path). */
    public const MEDIA_DELETED = 'media.deleted';

    /** Перед содержимым записи на странице поста: (array $post). */
    public const ENTRY_CONTENT_BEFORE = 'entry.content.before';

    /** После содержимого записи на странице поста: (array $post). */
    public const ENTRY_CONTENT_AFTER = 'entry.content.after';

    /** Действия на строке реакций под записью (справа, компактно): (array $post). */
    public const ENTRY_ACTIONS = 'entry.actions';

    /** Перед карточкой записи в ленте/списке: (array $post). */
    public const ENTRY_CARD_BEFORE = 'entry.card.before';

    /** После карточки записи в ленте/списке: (array $post). */
    public const ENTRY_CARD_AFTER = 'entry.card.after';

    /** Перед шапкой страницы-списка: (array $context), type = home|category|tag|archive|search|categories|author. */
    public const LISTING_HEADER_BEFORE = 'listing.header.before';

    /** После шапки страницы-списка: (array $context). */
    public const LISTING_HEADER_AFTER = 'listing.header.after';

    /** Пустое состояние главной ленты: (array $context), type=home, feed=<id>; вывести HTML или ничего. */
    public const LISTING_EMPTY = 'listing.empty';

    /** Страница автора, перед карточкой: (array $author). */
    public const AUTHOR_PROFILE_BEFORE = 'author.profile.before';

    /** В карточке автора рядом с аватаркой: (array $author). */
    public const AUTHOR_PROFILE_CARD = 'author.profile.card';

    /** Страница автора, после списка записей: (array $author). */
    public const AUTHOR_PROFILE_AFTER = 'author.profile.after';

    /** Запись удалена в админке: (int $id). */
    public const ENTRY_DELETED = 'entry.deleted';

    /** Регистрация читателя: (int $id, string $email, string $username). */
    public const USER_REGISTERED = 'user.registered';

    /** Форма регистрации, перед капчей. Аргументов нет. */
    public const AUTH_REGISTER_FIELDS = 'auth.register.fields';

    /** Пользователь создан, до входа: (int $id, RequestInterface $request). */
    public const AUTH_REGISTER_SAVED = 'auth.register.saved';

    /** Форма профиля в кабинете: (array $user). */
    public const AUTH_PROFILE_FIELDS = 'auth.profile.fields';

    /** Дополнительные секции личного кабинета: (array $user). */
    public const AUTH_ACCOUNT_SECTIONS = 'auth.account.sections';

    /** Профиль сохранён: (array $user, RequestInterface $request). */
    public const AUTH_PROFILE_SAVED = 'auth.profile.saved';

    /** Успешный вход: (array $user). */
    public const USER_LOGIN = 'user.login';

    /** Выход: (int $userId). */
    public const USER_LOGOUT = 'user.logout';

    /** Смена статуса комментария: (int $id, string $status). */
    public const COMMENT_STATUS_CHANGED = 'comment.status_changed';

    /** Комментарий удалён: (int $id, string $by: admin|moderator|author). */
    public const COMMENT_DELETED = 'comment.deleted';

    /** Категория или тег созданы/изменены: (int $id, string $type, string $action). */
    public const TERM_SAVED = 'term.saved';

    /** Категория или тег удалены: (int $id, string $type). */
    public const TERM_DELETED = 'term.deleted';

    /** Сохранены настройки сайта: (array $values, string $section). */
    public const SETTINGS_SAVED = 'settings.saved';

    // ----------------------------------------------------------------- Фильтры

    /** Готовый HTML записи: (string $html, array $post). */
    public const FILTER_ENTRY_CONTENT = 'entry.content';

    /** Заголовок записи: (string $title, array $post). */
    public const FILTER_ENTRY_TITLE = 'entry.title';

    /** Анонс записи: (string $text, array $post). */
    public const FILTER_ENTRY_EXCERPT = 'entry.excerpt';

    /** meta description страницы: (string $text, array $context). */
    public const FILTER_SEO_DESCRIPTION = 'seo.description';

    /** Признак спама для комментария: (bool $isSpam, array $data). */
    public const FILTER_COMMENT_SPAM_CHECK = 'comment.spam_check';

    /**
     * Пункты публичного меню: (array $items), каждый пункт — ['label', 'url', 'target'].
     * Плагин может добавить, изменить или удалить пункт.
     */
    public const FILTER_NAV_ITEMS = 'nav.items';

    /**
     * Пункты выпадающего меню пользователя в шапке: (array $items, array $user).
     * Каждый пункт — ['label', 'url']; можно добавить, изменить или убрать пункт.
     * Базовые пункты — автор, настройки профиля и мои комментарии.
     */
    public const FILTER_USER_MENU_ITEMS = 'user.menu.items';

    /**
     * Адрес кнопки «Новая запись» в шапке публичных тем: (string $url).
     * Пустая строка скрывает кнопку; плагин может подставить свой редактор.
     */
    public const FILTER_ENTRY_NEW_URL = 'entry.new_url';

    /**
     * Адрес ссылки «Редактировать» на странице полной записи: (string $url, array $post).
     * Пустая строка скрывает ссылку; плагин может вести в свой редактор.
     */
    public const FILTER_ENTRY_EDIT_URL = 'entry.edit_url';

    /** Ошибки полей регистрации: (array $errors, RequestInterface $request). */
    public const FILTER_AUTH_REGISTER_ERRORS = 'auth.register.errors';

    /** Ошибки полей профиля: (array $errors, RequestInterface $request, array $user). */
    public const FILTER_AUTH_PROFILE_ERRORS = 'auth.profile.errors';

    /** Выборка записей на странице автора: (callable $fetch, array $author). */
    public const FILTER_AUTHOR_ENTRIES = 'author.entries';

    /**
     * Условие выборки записей в публичных лентах и списках:
     * (array $condition, ?array $viewer, array $context).
     *
     * $condition — ['sql' => string, 'params' => array<int, mixed>] с алиасом `p`;
     * $context['scope'] — feed|category|tag|author|search|archive|type.
     * Плагин может расширить условие, например добавить записи из подписок.
     */
    public const FILTER_FEED_VISIBILITY = 'feed.visibility';

    /**
     * Лента главной по умолчанию: (string $id, ?array $viewer).
     * Плагин может вернуть id своего провайдера для подходящего зрителя.
     */
    public const FILTER_FEED_DEFAULT = 'feed.default';

    /** Данные блока редактора до санитайза: ($data, string $type, array $blockData). */
    public const FILTER_EDITOR_BLOCK_DATA = 'editor.block.data';

    /** Рендер блока редактора: ($html, string $type, array $blockData). */
    public const FILTER_EDITOR_BLOCK_RENDER = 'editor.block.render';

    /** Правила встраивания внешнего контента (блок embed): (array $rules). */
    public const FILTER_EMBED_RULES = 'embed.rules';

    /** Точка после блока подписки на странице /subscribe (форма e-mail-рассылки). */
    public const SUBSCRIBE_AFTER = 'subscribe.after';

    /** Периодическое обслуживание (cron / автозапуск): очередь рассылок и т.п. */
    public const MAINTENANCE_TICK = 'maintenance.tick';

    /** Префикс динамических фильтров шорткодов: shortcode.{name}. */
    public const SHORTCODE_PREFIX = 'shortcode.';

    // Совместимость со старыми именами констант; значения канонические entry.*.
    public const POST_SAVED = self::ENTRY_SAVED;
    public const POST_DELETED = self::ENTRY_DELETED;
    public const POST_CONTENT_BEFORE = self::ENTRY_CONTENT_BEFORE;
    public const POST_CONTENT_AFTER = self::ENTRY_CONTENT_AFTER;
    public const POST_ACTIONS = self::ENTRY_ACTIONS;
    public const POST_CARD_BEFORE = self::ENTRY_CARD_BEFORE;
    public const POST_CARD_AFTER = self::ENTRY_CARD_AFTER;
    public const ADMIN_POST_EDIT_TOOLBAR = self::ADMIN_ENTRY_EDIT_TOOLBAR;
    public const ADMIN_POST_EDIT_BOX = self::ADMIN_ENTRY_EDIT_BOX;
    public const FILTER_POST_CONTENT = self::FILTER_ENTRY_CONTENT;
    public const FILTER_POST_TITLE = self::FILTER_ENTRY_TITLE;
    public const FILTER_POST_EXCERPT = self::FILTER_ENTRY_EXCERPT;
    public const FILTER_POST_NEW_URL = self::FILTER_ENTRY_NEW_URL;
    public const FILTER_POST_EDIT_URL = self::FILTER_ENTRY_EDIT_URL;
    public const FILTER_AUTHOR_POSTS = self::FILTER_AUTHOR_ENTRIES;
}
