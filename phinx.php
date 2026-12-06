<?php

declare(strict_types=1);

/*
 * Настройки Phinx берутся из того же файла, что и само приложение
 * (config/database-local.php), чтобы установщик и миграции не расходились.
 */

$dbConfig = require __DIR__ . '/config/database-local.php';
$db = $dbConfig['db.settings.list']['mysql.name'] ?? [];

$value = static function (string $part): string {
    return explode('=', $part, 2)[1] ?? '';
};

$dsnHost = (string) ($db[0] ?? 'mysql:host=localhost');
$port = $value((string) ($db[1] ?? 'port=3306')) ?: '3306';
$name = $value((string) ($db[2] ?? 'dbname=myblog')) ?: 'myblog';
$charset = $value((string) ($db[3] ?? 'charset=utf8mb4')) ?: 'utf8mb4';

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
            'host' => $value($dsnHost),
            'port' => (int) $port,
            'name' => $name,
            'user' => (string) ($db['user'] ?? ''),
            'pass' => (string) ($db['pass'] ?? ''),
            'charset' => $charset,
            'collation' => 'utf8mb4_unicode_ci',
        ],
    ],
];
