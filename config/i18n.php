<?php

declare(strict_types=1);

/*
 * Языки интерфейса.
 *
 * Локали описываются данными: список языков, fallback-цепочка, формат
 * плюрализации и параметры Intl. Новый язык добавляется записью в этот
 * массив, а не правками контроллеров и шаблонов.
 *
 * `native` используется в переключателе языка; `name` — для админки.
 * `fallback` — языки, среди которых ищется перевод отсутствующего ключа;
 * язык по умолчанию добавляется в конец цепочки автоматически.
 */
return [
    'default' => 'ru',

    'cookie' => 'lang',

    // Ключ user_meta, в котором хранится выбор языка авторизованного читателя.
    'user_meta_key' => 'locale',

    // Учитывать ли HTTP_ACCEPT_LANGUAGE, когда нет выбора пользователя/cookie.
    'accept_language' => true,

    'locales' => [
        'ru' => [
            'name' => 'Русский',
            'native' => 'Русский',
            'intl' => 'ru_RU',
            'plural' => 'ru',
            'fallback' => ['ru', 'en'],
            'months' => [
                'января', 'февраля', 'марта', 'апреля', 'мая', 'июня',
                'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря',
            ],
            'months_nominative' => [
                'январь', 'февраль', 'март', 'апрель', 'май', 'июнь',
                'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь',
            ],
            'formats' => [
                'date_short' => 'd.m.Y',
                'date_short_time' => 'd.m.Y H:i',
                'date_time' => 'H:i',
                'date_long' => 'j F Y',
                'date_long_time' => 'j F Y, H:i',
                'date_month_year' => 'M Y',
                'today' => 'сегодня',
                'today_time' => 'сегодня в {time}',
                'yesterday' => 'вчера',
                'yesterday_time' => 'вчера в {time}',
                'decimal_separator' => ',',
                'thousands_separator' => ' ',
                'currency_decimals' => 2,
                'currency_pattern' => '{value} {symbol}',
            ],
            'currency_symbols' => ['RUB' => '₽', 'USD' => '$', 'EUR' => '€'],
        ],
        'en' => [
            'name' => 'English',
            'native' => 'English',
            'intl' => 'en_US',
            'plural' => 'en',
            'fallback' => ['en', 'ru'],
            'months' => [
                'January', 'February', 'March', 'April', 'May', 'June',
                'July', 'August', 'September', 'October', 'November', 'December',
            ],
            'months_nominative' => [
                'January', 'February', 'March', 'April', 'May', 'June',
                'July', 'August', 'September', 'October', 'November', 'December',
            ],
            'formats' => [
                'date_short' => 'm/d/Y',
                'date_short_time' => 'm/d/Y H:i',
                'date_time' => 'H:i',
                'date_long' => 'F j, Y',
                'date_long_time' => 'F j, Y, H:i',
                'date_month_year' => 'M Y',
                'today' => 'Today',
                'today_time' => 'Today at {time}',
                'yesterday' => 'Yesterday',
                'yesterday_time' => 'Yesterday at {time}',
                'decimal_separator' => '.',
                'thousands_separator' => ',',
                'currency_decimals' => 2,
                'currency_pattern' => '{symbol}{value}',
            ],
            'currency_symbols' => ['RUB' => '₽', 'USD' => '$', 'EUR' => '€'],
        ],
    ],
];
