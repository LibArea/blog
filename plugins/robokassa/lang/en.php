<?php

declare(strict_types=1);

return [
    'name' => 'Robokassa',
    'description' => 'Online payments via Robokassa: purchases of paid posts. Enter your shop login and passwords #1 and #2, and add the notification URL /plugin/robokassa/result in your Robokassa account.',
    'gateway_label' => 'Robokassa',
    'settings_enabled_label' => 'Enable payments',
    'settings_enabled_help' => 'Turn off to temporarily hide Robokassa payments.',
    'settings_login_label' => 'Shop login',
    'settings_login_help' => 'MerchantLogin from the Robokassa shop technical settings.',
    'settings_password1_label' => 'Password1',
    'settings_password1_help' => 'Password #1 used to sign the payment request.',
    'settings_password2_label' => 'Password2',
    'settings_password2_help' => 'Password #2 used to verify the ResultURL signature.',
    'settings_hash_label' => 'Signature algorithm',
    'settings_hash_help' => 'Must match the hash algorithm configured in Robokassa technical settings.',
    'settings_test_label' => 'Test mode',
    'settings_test_help' => 'Send IsTest=1. Use the test passwords from your Robokassa account.',
    'settings_currency_label' => 'Shop currency',
    'settings_currency_help' => 'Settlement currency configured in your Robokassa account. Orders in another currency are not sent for payment.',
];
