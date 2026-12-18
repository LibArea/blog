<?php

declare(strict_types=1);

/**
 * Проверка: в app/Services и app/Models не должно быть зависимостей от Hleb.
 *
 * Правило слоёв (см. docs/architecture.md «Слои»): бизнес-логика (сервисы,
 * модели, валидаторы) не знает про фреймворк — она ходит только через наши
 * интерфейсы App\Contracts\* (Database, Session, Request, RuntimeConfig и др.).
 *
 * Единственное легальное место, где вызывается Hleb, — адаптеры
 * app/Models/Hleb*Adapter.php (оборачивают фреймворк за интерфейсом). В остальных
 * файлах Services и Models не должно быть ни `use Hleb\...`, ни прямых вызовов
 * (любой namespace `Hleb\*`: Static, Reference, Base\Container, исключения и т. п.).
 *
 *   php bin/check-framework-in-services.php            # показ проблем
 *   php bin/check-framework-in-services.php --check    # CI: ненулевой код при проблемах
 */

$root = dirname(__DIR__);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$ci = in_array('--check', $argv, true);

// Каталоги, в которых запрещён Hleb, кроме легальных адаптеров.
$scanDirs = [$root . '/app/Services', $root . '/app/Models'];

// Имена файлов, которым разрешено знать Hleb (обёртки фреймворка за интерфейсом
// и базовый хостинг-класс для плагинов — наследник Hleb\Controller).
$allowedFiles = [
    'HlebDatabaseAdapter.php',
    'HlebSessionAdapter.php',
    'HlebRequestAdapter.php',
    'HlebConfigAdapter.php',
    'HlebRedirectAdapter.php',
    'PluginController.php',
];

// Запрещённый namespace Hleb в области `use` и вызовах (любой Hleb\*, включая
// Hleb\Base\Container и исключения Hleb\Http*).
$patterns = [
    'Hleb\\',
];

$violations = [];

foreach ($scanDirs as $dir) {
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
        $baseName = $file->getFilename();

        if (in_array($baseName, $allowedFiles, true)) {
            continue;
        }

        $content = file_get_contents($path);
        if ($content === false) {
            continue;
        }

        foreach ($patterns as $needle) {
            $pos = 0;
            while (($pos = strpos($content, $needle, $pos)) !== false) {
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
}

if ($violations !== []) {
    fwrite(STDERR, "Hleb в бизнес-слое (см. docs/architecture.md «Слои»; только Hleb*Adapter можно):\n");
    foreach ($violations as $v) {
        fwrite(STDERR, "  $v\n");
    }
    exit($ci ? 1 : 0);
}

$dirs = array_map(fn (string $d): string => str_replace($root . DIRECTORY_SEPARATOR, '', $d), $scanDirs);
fwrite(STDOUT, "OK: " . implode(', ', $dirs) . " без зависимостей от Hleb\n");
exit(0);
