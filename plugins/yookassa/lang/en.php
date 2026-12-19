<?php

declare(strict_types=1);

return [
    'name' => 'YooKassa',
    'description' => 'Online payments via YooKassa: purchases of paid posts. Enter your shopId and secret key, and add the notification URL /plugin/yookassa/webhook in your YooKassa account.',
    'gateway_label' => 'YooKassa',
    'settings_enabled_label' => 'Enable payments',
    'settings_enabled_help' => 'Turn off to temporarily hide the payment button on the site.',
    'settings_shop_id_label' => 'shopId',
    'settings_shop_id_help' => 'Shop identifier from your YooKassa account.',
    'settings_secret_key_label' => 'Secret key',
    'settings_secret_key_help' => 'Shop API secret key. Use a YooKassa test shop for verification.',
];
