<?php

declare(strict_types=1);

/*
 * Настройки Phinx берутся из того же .env, что и само приложение,
 * чтобы установщик и миграции не расходились.
 */

require __DIR__ . '/app/Bootstrap/Env.php';
\App\Bootstrap\Env::load(__DIR__ . '/.env');

$env = static function (string $key, string $default = ''): string {
    $value = getenv($key);

    return $value === false || $value === '' ? $default : $value;
};

return [
    'paths' => [
        'migrations' => __DIR__ . '/db/migrations',
        'seeds' => __DIR__ . '/db/seeds',
    ],
    'environments' => [
        'default_migration_table' => 'phinxlog',
        'default_environment' => 'local',
        'local' => [
            'adapter' => 'mysql',
            'host' => $env('DB_HOST', 'localhost'),
            'port' => (int) $env('DB_PORT', '3306'),
            'name' => $env('DB_NAME', 'myblog'),
            'user' => $env('DB_USER', 'root'),
            'pass' => (string) (getenv('DB_PASS') === false ? '' : getenv('DB_PASS')),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
        ],
    ],
];
