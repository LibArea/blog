<?php

declare(strict_types=1);

return [
    'name' => 'ЮKassa',
    'description' => 'Приём онлайн-оплаты через ЮKassa: покупка платных записей. Укажите shopId и секретный ключ магазина, а в личном кабинете ЮKassa добавьте URL уведомлений /plugin/yookassa/webhook.',
    'gateway_label' => 'ЮKassa',
    'settings_enabled_label' => 'Включить оплату',
    'settings_enabled_help' => 'Выключите, чтобы временно скрыть кнопку оплаты на сайте.',
    'settings_shop_id_label' => 'shopId',
    'settings_shop_id_help' => 'Идентификатор магазина из личного кабинета ЮKassa.',
    'settings_secret_key_label' => 'Секретный ключ',
    'settings_secret_key_help' => 'Секретный ключ API магазина. Для проверки используйте тестовый магазин ЮKassa.',
];
