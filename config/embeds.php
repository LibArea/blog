<?php

declare(strict_types=1);

/*
 * Правила встройки внешнего контента (блок «Встройка» в редакторе).
 *
 * Ключ — идентификатор провайдера. В блоке записи хранится только ссылка
 * автора, а провайдер и адрес iframe вычисляются при рендере по этим правилам.
 * Если сервис сменил формат ссылок, достаточно поправить или добавить шаблон
 * в patterns (и новый домен в hosts) — старые записи заработают без правок.
 *
 * Поля правила:
 *   title    — подпись для iframe и редактора;
 *   hosts    — источники для CSP frame-src (только https);
 *   patterns — регулярные выражения с именованными группами;
 *   iframe   — шаблон адреса iframe, {группа} подставляется из совпадения;
 *   ratio    — пропорции кадра: 16x9, 4x3, 1x1 или auto;
 *   allow    — значение атрибута allow (разрешения iframe), можно пусто.
 *
 * Плагины могут добавить или изменить правила фильтром `embed.rules`.
 */

return [
    'youtube' => [
        'title' => 'YouTube',
        'hosts' => ['https://www.youtube-nocookie.com'],
        'patterns' => [
            '~^https?://(?:www\.|m\.)?youtube\.com/watch\?(?:[^#]*&)?v=(?<id>[A-Za-z0-9_-]{6,20})(?:$|[&#])~i',
            '~^https?://youtu\.be/(?<id>[A-Za-z0-9_-]{6,20})(?:$|[?#/])~i',
            '~^https?://(?:www\.|m\.)?youtube\.com/shorts/(?<id>[A-Za-z0-9_-]{6,20})(?:$|[?#/])~i',
            '~^https?://(?:www\.|m\.)?youtube\.com/embed/(?<id>[A-Za-z0-9_-]{6,20})(?:$|[?#/])~i',
            '~^https?://(?:www\.|m\.)?youtube\.com/live/(?<id>[A-Za-z0-9_-]{6,20})(?:$|[?#/])~i',
            '~^https?://(?:www\.)?youtube-nocookie\.com/embed/(?<id>[A-Za-z0-9_-]{6,20})(?:$|[?#/])~i',
        ],
        'iframe' => 'https://www.youtube-nocookie.com/embed/{id}',
        'ratio' => '16x9',
        'allow' => 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share',
    ],
    'vk' => [
        'title' => 'ВКонтакте',
        'hosts' => ['https://vk.com'],
        'patterns' => [
            '~^https?://(?:m\.|www\.)?vk\.com/video(?<oid>-?\d+)_(?<id>\d+)(?:$|[?#])~i',
            '~^https?://(?:m\.|www\.)?vkvideo\.ru/video(?<oid>-?\d+)_(?<id>\d+)(?:$|[?#])~i',
            '~^https?://(?:m\.|www\.)?vk\.com/video_ext\.php(?=[?#])(?=[^#]*(?:[?&])oid=(?<oid>-?\d+))(?=[^#]*(?:[?&])id=(?<id>\d+))~i',
            '~^https?://(?:m\.|www\.)?vk\.com/video(?=[?#])(?=[^#]*(?:[?&])z=video(?<oid>-?\d+)_(?<id>\d+))~i',
        ],
        'iframe' => 'https://vk.com/video_ext.php?oid={oid}&id={id}&hd=2',
        'ratio' => '16x9',
        'allow' => 'autoplay; encrypted-media; fullscreen; picture-in-picture; screen-wake-lock',
    ],
    'rutube' => [
        'title' => 'Rutube',
        'hosts' => ['https://rutube.ru'],
        'patterns' => [
            '~^https?://(?:www\.)?rutube\.ru/video/(?<id>[0-9a-f]{32})(?:$|[?#/])~i',
            '~^https?://(?:www\.)?rutube\.ru/video/embed/(?<id>[0-9a-f]{32})(?:$|[?#/])~i',
            '~^https?://(?:www\.)?rutube\.ru/play/embed/(?<id>[0-9a-f]{32})(?:$|[?#/])~i',
            '~^https?://(?:www\.)?rutube\.ru/shorts/(?<id>[0-9a-f]{32})(?:$|[?#/])~i',
        ],
        'iframe' => 'https://rutube.ru/play/embed/{id}',
        'ratio' => '16x9',
        'allow' => 'autoplay; encrypted-media; fullscreen; picture-in-picture',
    ],
    'telegram' => [
        'title' => 'Telegram',
        'hosts' => ['https://t.me'],
        'patterns' => [
            '~^https?://(?:www\.)?(?:t|telegram)\.me/(?<channel>[A-Za-z][A-Za-z0-9_]{3,63})/(?<post>\d+)(?:$|[?#])~i',
        ],
        'iframe' => 'https://t.me/{channel}/{post}?embed=1&mode=tme',
        'ratio' => 'auto',
        'allow' => 'autoplay; encrypted-media; picture-in-picture',
    ],
];
