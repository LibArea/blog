<?php

declare(strict_types=1);

/**
 * Проверка: SQL-запросы в приложении, миграциях и тестах не должны выбирать
 * все столбцы через `SELECT *` или `SELECT alias.*`.
 *
 * Новые столбцы должны попадать в выборку только явно — иначе служебные поля
 * (хеши, индексы поиска) незаметно попадают в ответы, экспорт и дампы.
 *
 *   php bin/check-sql-columns.php            # показать нарушения
 *   php bin/check-sql-columns.php --check    # CI: ненулевой код при нарушениях
 */

$root = dirname(__DIR__);
$dirs = [$root . '/app', $root . '/db/migrations', $root . '/plugins', $root . '/tests'];

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

$ci = in_array('--check', $argv, true);
$violations = [];

foreach ($dirs as $dir) {
    if (!is_dir($dir)) {
        continue;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $path = $file->getPathname();
        $content = file_get_contents($path);
        if ($content === false) {
            continue;
        }

        if (preg_match_all('/\bSELECT\s+(?:DISTINCT\s+)?(?:`?\w+`?\.)?\*/i', $content, $matches, PREG_OFFSET_CAPTURE) === false) {
            continue;
        }

        foreach ($matches[0] as [$match, $offset]) {
            $line = substr_count(substr($content, 0, (int) $offset), "\n") + 1;
            $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
            $violations[] = $relative . ':' . $line . ': ' . trim((string) $match);
        }
    }
}

if ($violations === []) {
    echo "OK: SELECT * не найден в app, db/migrations, plugins и tests.\n";
    exit(0);
}

echo "Найдены запросы с неявным списком столбцов:\n";
foreach ($violations as $violation) {
    echo '  - ' . $violation . "\n";
}

if ($ci) {
    exit(1);
}

exit(0);
