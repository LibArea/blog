<?php

declare(strict_types=1);

/**
 * Проверка: все файлы миграций ядра и плагинов применены к базе из .env.
 *
 *   php bin/check-migrations.php            # показ проблем (код 0)
 *   php bin/check-migrations.php --check    # pre-deploy/CI: ненулевой код при расхождении
 */

$root = dirname(__DIR__);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require $root . '/vendor/autoload.php';

$ci = in_array('--check', $argv, true);
$status = (new \App\Services\System\SchemaStatus($root))->pending();
$pluginPending = [];
$pdo = null;

try {
    $pdo = (new \App\Services\Installer($root))->pdo();
} catch (\Throwable) {
    // Ошибка подключения уже попадёт в $status['error'].
}

if ($pdo !== null) {
    $pluginPending = \App\Commands\Migrate::pendingPluginLabels($root, $pdo);
}

$corePending = array_map(
    static fn (array $item): string => 'core:' . $item['version'] . ' (' . $item['file'] . ')',
    $status['pending']
);
$problems = [];

if (!$status['ok']) {
    $problems[] = 'Не удалось проверить миграции: ' . (string) ($status['error'] ?? 'ошибка подключения к БД');
}

foreach (array_merge($corePending, $pluginPending) as $problem) {
    $problems[] = 'Не применена миграция ' . $problem;
}

if ($problems !== []) {
    fwrite(STDERR, "Расхождение миграций и базы данных:\n");
    foreach ($problems as $problem) {
        fwrite(STDERR, '  - ' . $problem . "\n");
    }
    fwrite(STDERR, "Примените миграции: php console migrate\n");
    exit($ci ? 1 : 0);
}

echo sprintf(
    "OK: миграции ядра и плагинов применены (ядро: %d/%d, ожидающих плагинов: 0).\n",
    $status['applied'],
    $status['total']
);
exit(0);
