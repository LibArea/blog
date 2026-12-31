<?php

declare(strict_types=1);

/**
 * Проверка: в app/Services и app/Models не должно быть прямых обращений к БД.
 *
 * Правило слоёв (см. docs/architecture.md «Доступ к БД»): доступ к базе идёт
 * только через модели (app/Models/*). Контроллер и сервис не вызывают
 * Db::run() и не содержат SQL-строк. Модели получают App\Contracts\Database
 * через конструктор и тоже не обращаются к фасаду Db::.
 *
 * Этот скрипт ищет в app/Services и app/Models вызовы `Db::` (кроме фасада
 * Db.php, адаптера HlebDatabaseAdapter.php и статического SQL-билдера
 * PublishedScope.php, которому нужен только Database::quote для типа записи)
 * и прерывается с ненулевым кодом, если что-то найдено, чтобы регрессия
 * «вернули SQL в сервисы или обход DI» ловилась в CI.
 *
 *   php bin/check-db-in-services.php            # показ проблем
 *   php bin/check-db-in-services.php --check    # CI: ненулевой код при проблемах
 */

$root = dirname(__DIR__);
$scanDirs = [$root . '/app/Services', $root . '/app/Models'];
$excludedFiles = [
    'app/Models/Db.php',
    'app/Models/HlebDatabaseAdapter.php',
    // Статический SQL-билдер условия публикации: DI здесь неоткуда взять,
    // а Database::quote() нужен только для проверенного типа записи.
    'app/Models/PublishedScope.php',
];

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$ci = in_array('--check', $argv, true);

foreach ($scanDirs as $dir) {
    if (!is_dir($dir)) {
        fwrite(STDERR, "Каталог не найден: $dir\n");
        exit(1);
    }
}

// В app/Models запрещён любой вызов фасада Db:: — модели работают только
// через внедрённый App\Contracts\Database. В app/Services сохранён прежний
// набор паттернов: Db::transaction()/Db::hasTable() там пока остаются
// задокументированным техническим долгом (см. docs/architecture.md).
$dirConfig = [
    'app/Services' => [
        'patterns' => [
            '\\Db::run(',
            'Db::run(',
            'Hleb\\Static\\Db',
        ],
        'excluded' => [],
    ],
    'app/Models' => [
        'patterns' => [
            '\\Db::run(',
            'Db::run(',
            'Db::lastId(',
            'Db::transaction(',
            'Db::hasTable(',
            'Db::adapter(',
            'Hleb\\Static\\Db',
        ],
        'excluded' => $excludedFiles,
    ],
];

$violations = [];

foreach ($dirConfig as $dirname => $config) {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/' . $dirname, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $path = $file->getPathname();
        $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
        if (in_array($relative, $config['excluded'], true)) {
            continue;
        }
        $content = file_get_contents($path);
        if ($content === false) {
            continue;
        }
        foreach ($config['patterns'] as $needle) {
            $pos = 0;
            while (($pos = strpos($content, $needle, $pos)) !== false) {
                // Находим номер строки.
                $line = substr_count(substr($content, 0, $pos), "\n") + 1;
                $violations[] = sprintf(
                    '%s:%d: %s',
                    $relative,
                    $line,
                    trim(explode("\n", substr($content, $pos))[0])
                );
                $pos += strlen($needle);
            }
        }
    }
}

if ($violations !== []) {
    fwrite(STDERR, "Прямые обращения к БД в app/Services и app/Models (см. docs/architecture.md «Доступ к БД»):\n");
    foreach ($violations as $v) {
        fwrite(STDERR, "  $v\n");
    }
    exit($ci ? 1 : 0);
}

fwrite(STDOUT, "OK: app/Services и модели без прямых обращений к БД\n");
exit(0);
