<?php

declare(strict_types=1);

/*
 * Подготовка к переводу контента.
 *
 * Здесь фиксируется модель будущего перевода записей, таксономий, меню и
 * настроек. Пока переводы контента не включены: приложение работает в одном
 * языке (`default_locale`), а URL и SEO используют локализованные помощники.
 *
 * `default_locale` = null означает «взять язык сайта по умолчанию»
 * (настройка site.default_lang, иначе config/i18n.php).
 *
 * `url.strategy`:
 *   - none   — без изменений адресов (текущее поведение);
 *   - prefix — язык контента в первом сегменте: /en/search, /en/{slug}.
 *     Для языка по умолчанию префикс добавляется только при
 *     `default_locale_prefix => true`.
 *
 * `group_key` — имя будущего поля/таблицы для связи переводов одной сущности.
 * Общий идентификатор группы, а не parent_id: переводы равноправны и не
 * зависят от исходной записи.
 */
return [
    'enabled' => false,

    'default_locale' => null,

    'locales' => ['ru', 'en'],

    'translatable' => [
        'types' => ['post', 'page', 'question'],
        'taxonomies' => ['category', 'tag'],
        'settings' => [],
    ],

    // Если перевода нет — показывать язык по умолчанию.
    'fallback' => true,

    'group_key' => 'translation_group',

    'url' => [
        'strategy' => 'none',
        'default_locale_prefix' => false,
        // Первый сегмент этих путей никогда не трактуется как язык.
        'ignore_prefixes' => [
            '/admin', '/api', '/plugin', '/lang', '/theme-asset', '/theme.css',
            '/feed', '/feed.json', '/sitemap.xml', '/robots.txt', '/webmention',
            '/healthz', '/cron', '/preview', '/maintenance', '/assets', '/uploads',
            '/login', '/logout', '/register', '/forgot', '/reset', '/verify-email',
            '/account', '/notifications', '/oauth', '/pay', '/access', '/publish',
            '/series', '/comment', '/reactions', '/media',
        ],
    ],

    'hreflang' => [
        'enabled' => false,
        'x_default' => true,
    ],

    'routing' => [
        'locale_segment' => true,
    ],
];
