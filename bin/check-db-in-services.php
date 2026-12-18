<?php

declare(strict_types=1);

/**
 * Проверка: в app/Services не должно быть прямых обращений к БД.
 *
 * Правило слоёв (см. docs/architecture.md «Доступ к БД»): доступ к базе идёт
 * только через модели (app/Models/*). Контроллер и сервис не вызывают
 * Db::run() и не содержат SQL-строк.
 *
 * Этот скрипт ищет в app/Services вызовы `Db::run(` (и другие формы прямого
 * обращения к БД) и прерывается с ненулевым кодом, если что-то найдено, чтобы
 * регрессия «вернули SQL в сервисы» ловилась в CI.
 *
 *   php bin/check-db-in-services.php            # показ проблем
 *   php bin/check-db-in-services.php --check    # CI: ненулевой код при проблемах
 */

$root = dirname(__DIR__);
$servicesDir = $root . '/app/Services';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$ci = in_array('--check', $argv, true);

if (!is_dir($servicesDir)) {
    fwrite(STDERR, "Каталог не найден: $servicesDir\n");
    exit(1);
}

// Прямых обращений к БД должно не быть: вызовы Db::run и db->run в app/Services.
// Целевые паттерны: \Db::run(, Db::run(, ->run( (если держит коннект).
$patterns = [
    '\\Db::run(',
    'Db::run(',
    'Hleb\\Static\\Db',
];

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($servicesDir, FilesystemIterator::SKIP_DOTS)
);

$violations = [];

foreach ($iterator as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $path = $file->getPathname();
    $content = file_get_contents($path);
    if ($content === false) {
        continue;
    }
    foreach ($patterns as $needle) {
        $pos = 0;
        while (($pos = strpos($content, $needle, $pos)) !== false) {
            // Находим номер строки.
            $line = substr_count(substr($content, 0, $pos), "\n") + 1;
            $violations[] = sprintf(
                '%s:%d: %s',
                str_replace($root . DIRECTORY_SEPARATOR, '', $path),
                $line,
                trim(explode("\n", substr($content, $pos))[0])
            );
            $pos += strlen($needle);
        }
    }
}

if ($violations !== []) {
    fwrite(STDERR, "SQL в app/Services (см. docs/architecture.md «Доступ к БД»):\n");
    foreach ($violations as $v) {
        fwrite(STDERR, "  $v\n");
    }
    exit($ci ? 1 : 0);
}

fwrite(STDOUT, "OK: app/Services без прямых обращений к БД\n");
exit(0);
