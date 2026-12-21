<?php

declare(strict_types=1);

return [
    'name' => 'Робокасса',
    'description' => 'Приём онлайн-оплаты через Робокассу: покупка платных записей. Укажите логин магазина и пароли №1 и №2, а в личном кабинете Робокассы добавьте URL уведомлений /plugin/robokassa/result.',
    'gateway_label' => 'Robokassa',
    'settings_enabled_label' => 'Включить оплату',
    'settings_enabled_help' => 'Выключите, чтобы временно скрыть оплату через Robokassa.',
    'settings_login_label' => 'Логин магазина',
    'settings_login_help' => 'MerchantLogin из технических настроек магазина Robokassa.',
    'settings_password1_label' => 'Password1',
    'settings_password1_help' => 'Пароль №1 для формирования подписи платежа.',
    'settings_password2_label' => 'Password2',
    'settings_password2_help' => 'Пароль №2 для проверки подписи ResultURL.',
    'settings_hash_label' => 'Алгоритм подписи',
    'settings_hash_help' => 'Должен совпадать с алгоритмом расчёта хэша в технических настройках Robokassa.',
    'settings_test_label' => 'Тестовый режим',
    'settings_test_help' => 'Передавать IsTest=1. Используйте тестовые пароли из кабинета Robokassa.',
    'settings_currency_label' => 'Валюта магазина',
    'settings_currency_help' => 'Валюта расчётов, указанная в личном кабинете Robokassa. Заказы в другой валюте не отправляются на оплату.',
];
