<?php

declare(strict_types=1);

/**
 * Проверка: в бизнес-слое (app/Services, app/Models, app/helpers.php) не должно быть
 * зависимостей от фреймворка Hleb — ни классов, ни констант.
 *
 * Правило слоёв (см. docs/architecture.md «Слои»): бизнес-логика (сервисы,
 * модели, валидаторы) не знает про фреймворк — она ходит только через наши
 * интерфейсы App\Contracts\* (Database, Session, Request, RuntimeConfig и др.).
 *
 * Единственное легальное место, где вызывается Hleb, — адаптеры
 * app/Models/Hleb*Adapter.php (оборачивают фреймворк за интерфейсом) и
 * PluginController (базовый класс для контроллеров плагинов). В остальных
 * файлах бизнес-слоя ловится:
 *   - namespace `Hleb\*`    (классы фреймворка);
 *   - namespace `Phphleb\*` (пакет миграций фреймворка);
 *   - константы `HLEB_*`    (например HLEB_PUBLIC_DIR);
 *   - глобальный фасад `Route::` (маршруты Hleb).
 * Комментарии и строковые литералы не считаются — сканер разбирает токены.
 *
 * Известный технический долг из $knownDebt выводится отдельно и не валит
 * --check: иначе проверка была бы «красной» на существующем коде. Новое
 * нарушение — в том числе другой вид зависимости в том же файле — её уронит.
 *
 *   php bin/check-framework-in-services.php            # показ проблем
 *   php bin/check-framework-in-services.php --check    # CI: ненулевой код при проблемах
 */

$root = dirname(__DIR__);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/lib/framework-scan.php';

$ci = in_array('--check', $argv, true);

// Каталоги и файлы, в которых запрещён Hleb, кроме легальных адаптеров.
$scanPaths = [
    $root . '/app/Services',
    $root . '/app/Models',
    $root . '/app/helpers.php',
];

// Имена файлов, которым разрешено знать Hleb (обёртки фреймворка за интерфейсом
// и базовый хостинг-класс для плагинов — наследник Hleb\Controller).
$allowedFiles = [
    'HlebDatabaseAdapter.php',
    'HlebSessionAdapter.php',
    'HlebRequestAdapter.php',
    'HlebConfigAdapter.php',
    'HlebRedirectAdapter.php',
    'HlebUrlRouterAdapter.php',
    'HlebMigrationAdapter.php',
    'PluginController.php',
];

// Известный технический долг: путь => [вид зависимости => причина].
// Выводится в отчёте, но не блокирует --check; повод убрать — см. колонку «причина».
$knownDebt = [];

$violations = [];
$debt = [];

foreach (frameworkScanPaths($scanPaths) as $path) {
    if (in_array(basename($path), $allowedFiles, true)) {
        continue;
    }

    $relative = frameworkRelativePath($path, $root);

    foreach (frameworkScanFile($path) as $use) {
        $entry = sprintf('%s:%d: [%s] %s', $relative, $use['line'], $use['kind'], $use['text']);

        if (isset($knownDebt[$relative][$use['kind']])) {
            $debt[] = $entry . ' — ' . $knownDebt[$relative][$use['kind']];
            continue;
        }

        $violations[] = $entry;
    }
}

if ($debt !== []) {
    fwrite(STDOUT, "Известный долг (не блокирует --check):\n");
    foreach ($debt as $entry) {
        fwrite(STDOUT, "  $entry\n");
    }
}

if ($violations !== []) {
    fwrite(STDERR, "Hleb в бизнес-слое (см. docs/architecture.md «Слои»; только Hleb*Adapter и PluginController можно):\n");
    foreach ($violations as $v) {
        fwrite(STDERR, "  $v\n");
    }
    exit($ci ? 1 : 0);
}

$dirs = array_map(fn (string $d): string => str_replace($root . DIRECTORY_SEPARATOR, '', $d), $scanPaths);
fwrite(STDOUT, "OK: " . implode(', ', $dirs) . " без новых зависимостей от Hleb\n");
exit(0);
