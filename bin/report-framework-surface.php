<?php

declare(strict_types=1);

/**
 * Отчёт: где в проекте используется фреймворк Hleb, по слоям.
 *
 * Помогает оценить объём границы фреймворка перед возможной заменой:
 * показывает, в скольких файлах и сколько раз встречаются `Hleb\*`,
 * `Phphleb\*` и константы `HLEB_*` в каждом слое. Результат справочный,
 * код возврата всегда 0 (это не проверка, а карта).
 *
 *   php bin/report-framework-surface.php            # таблица по слоям
 *   php bin/report-framework-surface.php --files    # + файлы с количеством ссылок
 */

$root = dirname(__DIR__);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/lib/framework-scan.php';

$withFiles = in_array('--files', $argv, true);

// Слой => путь (каталог или один файл). Порядок — от ядра к границе.
$layers = [
    'app/Services (ядро)' => 'app/Services',
    'app/Models (ядро)' => 'app/Models',
    'app/helpers.php (ядро)' => 'app/helpers.php',
    'app/Controllers (граница)' => 'app/Controllers',
    'app/Commands (граница)' => 'app/Commands',
    'app/Middlewares (граница)' => 'app/Middlewares',
    'app/Bootstrap (граница)' => 'app/Bootstrap',
    'routes (граница)' => 'routes',
    'config (граница)' => 'config',
    'db/migrations (граница)' => 'db/migrations',
    'plugins (расширения)' => 'plugins',
    'public (точка входа)' => 'public',
    'console (точка входа)' => 'console',
    'tests (тесты)' => 'tests',
];

$rows = [];
$totalFiles = 0;
$totalTouched = 0;
$totalUses = 0;

foreach ($layers as $label => $rel) {
    $files = frameworkScanPaths([$root . '/' . $rel]);
    $touched = [];
    $uses = 0;

    foreach ($files as $path) {
        $found = frameworkScanFile($path);
        if ($found === []) {
            continue;
        }

        $relative = frameworkRelativePath($path, $root);
        $touched[$relative] = count($found);
        $uses += count($found);
    }

    $rows[] = [
        'label' => $label,
        'files' => count($files),
        'touched' => count($touched),
        'uses' => $uses,
        'touchedFiles' => $touched,
    ];

    $totalFiles += count($files);
    $totalTouched += count($touched);
    $totalUses += $uses;
}

$width = max(array_map(static fn (array $r): int => mb_strlen($r['label']), $rows));
$width = max($width, mb_strlen('Слой'));

printf("%-{$width}s  %7s  %8s  %9s\n", 'Слой', 'Файлов', 'С Hleb', 'Вхождений');
echo str_repeat('-', $width + 30) . "\n";

foreach ($rows as $row) {
    printf(
        "%-{$width}s  %7d  %8d  %9d\n",
        $row['label'],
        $row['files'],
        $row['touched'],
        $row['uses']
    );

    if ($withFiles) {
        foreach ($row['touchedFiles'] as $file => $count) {
            printf("    %s (%d)\n", $file, $count);
        }
    }
}

echo str_repeat('-', $width + 30) . "\n";
printf("%-{$width}s  %7d  %8d  %9d\n", 'ИТОГО', $totalFiles, $totalTouched, $totalUses);
