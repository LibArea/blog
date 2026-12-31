<?php

declare(strict_types=1);

/**
 * Сборка релизного архива для GitHub.
 *
 *   php bin/build-release.php                        # без dev-зависимостей
 *   php bin/build-release.php --keep-dev             # вместе с PHPUnit/PHPStan
 *   php bin/build-release.php --github --version=0.7 # архив для репозитория
 *   php bin/build-release.php --out=D:/myblog.zip
 *   php bin/build-release.php --no-vendor --prefix=myblog-0.6.4 --out=D:/myblog-github.zip
 *
 * С `--github` в архив попадают tests/ (включая E2E), package.json, package-lock.json,
 * playwright.config.js, phpunit.xml(.dist), phpstan*, .github и .gitignore,
 * а vendor — нет; обычный архив их не содержит.
 *
 * В обычный архив не попадают: .env, tests/, phpstan*, phpunit.xml, .github,
 * кэши и бэкапы storage/, загруженные файлы. Dev-пакеты из vendor
 * удаляются, автозагрузчик перегенерируется без них.
 *
 * Любая обязательная операция (копирование, генерация автозагрузчика, запись
 * ZIP, проверка архива) при ошибке прерывает сборку с ненулевым кодом:
 * готовый релиз публикуется только после повторного открытия и проверки.
 */

$root = dirname(__DIR__);

$args = $argv;
array_shift($args);
$keepDev = in_array('--keep-dev', $args, true);
$noVendor = in_array('--no-vendor', $args, true);
$github = in_array('--github', $args, true);
if ($github) {
    // Архив для репозитория: с тестами и dev-конфигами, без vendor.
    $noVendor = true;
}
$prefix = '';
$out = null;
$versionArg = null;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--out=')) {
        $out = substr($arg, 6);
    }
    if (str_starts_with($arg, '--version=')) {
        $versionArg = substr($arg, 10);
    }
    if (str_starts_with($arg, '--prefix=')) {
        $prefix = trim(substr($arg, 9), '/');
    }
}

if (!class_exists(ZipArchive::class)) {
    fwrite(STDERR, "Нужно расширение zip (extension=zip в php.ini).\n");
    exit(1);
}

$version = trim((string) $versionArg);
if ($version === '') {
    $version = trim((string) @shell_exec('git describe --tags --always 2>NUL'));
}
if ($version === '' || str_starts_with($version, 'fatal')) {
    $version = date('Y.m.d');
}
$out ??= $root . '/dist/myblog-' . preg_replace('/[^A-Za-z0-9._-]/', '-', $version) . '.zip';

$outDir = dirname($out);
if (!is_dir($outDir) && !@mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    fwrite(STDERR, "Не удалось создать каталог для архива: $outDir\n");
    exit(1);
}

/**
 * Копирует каталог, пропуская служебные и пользовательские файлы.
 * Любая ошибка копирования прерывает сборку.
 */
function copyTree(string $src, string $dst, string $rel): int
{
    $count = 0;
    $skipDirs = ['.git', '.github', '.idea', '.vscode', '.osp', '.phpunit.cache', 'node_modules', '_orig'];

    foreach (scandir($src) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $from = $src . '/' . $item;
        $to = $dst . '/' . $item;
        $path = $rel . '/' . $item;

        if (in_array($item, $skipDirs, true)) {
            continue;
        }

        if (is_dir($from)) {
            if (!is_dir($to) && !@mkdir($to, 0775, true) && !is_dir($to)) {
                throw new RuntimeException('Не удалось создать каталог: ' . $path);
            }
            if ($path === 'public/uploads') {
                continue;
            }
            $count += copyTree($from, $to, $path);
            continue;
        }

        if (str_starts_with($path, 'public/uploads/')
            && $path !== 'public/uploads/.gitkeep'
            && $path !== 'public/uploads/.htaccess'
        ) {
            continue;
        }

        // Локальный верификационный файл IndexNow не должен попадать в релиз.
        if ($rel === 'public' && preg_match('/^[a-f0-9]{32}\.txt$/i', $item) === 1) {
            continue;
        }

        if (!@copy($from, $to)) {
            throw new RuntimeException('Не удалось скопировать файл: ' . $path);
        }
        $count++;
    }

    return $count;
}

/** Рекурсивное удаление. */
function removeTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }

    @rmdir($path);
}

/**
 * Повторно открывает собранный архив и проверяет обязательные файлы.
 * Без точки входа, VERSION или нужного автозагрузчика релиз не публикуется.
 */
function verifyReleaseArchive(string $zipPath, string $prefix, bool $withVendor): void
{
    $zip = new ZipArchive();
    $code = @$zip->open($zipPath);
    if ($code !== true) {
        throw new RuntimeException('Собранный архив не открывается для проверки (код ' . (string) $code . ').');
    }

    $prefixPath = $prefix !== '' ? $prefix . '/' : '';
    $required = [
        'public/index.php',
        'public/install.php',
        'bin/install.php',
        'console',
        'VERSION',
    ];
    if ($withVendor) {
        $required[] = 'vendor/autoload.php';
    }

    foreach ($required as $file) {
        if ($zip->locateName($prefixPath . $file) === false) {
            $zip->close();
            throw new RuntimeException('В архиве отсутствует обязательный файл: ' . $file);
        }
    }

    if (!$withVendor && $zip->locateName($prefixPath . 'vendor/autoload.php') !== false) {
        $zip->close();
        throw new RuntimeException('В архиве без vendor обнаружен vendor/autoload.php.');
    }

    $zip->close();
}

$temp = sys_get_temp_dir() . '/myblog-release-' . bin2hex(random_bytes(4));
if (!@mkdir($temp, 0775, true) && !is_dir($temp)) {
    fwrite(STDERR, "Не удалось создать временный каталог: $temp\n");
    exit(1);
}

$tmpZip = '';
$files = 0;
$removedDev = 0;
$copied = 0;

try {
    $sourceDirs = ['app', 'bin', 'config', 'db', 'docs', 'plugins', 'public', 'routes', 'themes'];
    if (!$noVendor) {
        $sourceDirs[] = 'vendor';
    }
    if ($github) {
        $sourceDirs[] = 'tests';
    }

    foreach ($sourceDirs as $dir) {
        $target = $temp . '/' . $dir;
        if (!is_dir($target) && !@mkdir($target, 0775, true) && !is_dir($target)) {
            throw new RuntimeException('Не удалось создать каталог: ' . $dir);
        }
        $copied += copyTree($root . '/' . $dir, $target, $dir);
    }

    $rootFiles = ['composer.json', 'composer.lock', 'console', '.env.example', '.htaccess', 'README.md', 'README.ru.md', 'LICENSE', 'CHANGELOG.md', 'SECURITY.md', 'VERSION'];
    if ($github) {
        $rootFiles = array_merge($rootFiles, [
            '.gitignore', '.gitattributes', '.php-cs-fixer.dist.php', 'phpstan.neon', 'phpstan-baseline.neon', 'phpunit.xml', 'phpunit.xml.dist',
            'package.json', 'package-lock.json', 'playwright.config.js',
        ]);
    }

    foreach ($rootFiles as $file) {
        if (!is_file($root . '/' . $file)) {
            continue;
        }
        if (!@copy($root . '/' . $file, $temp . '/' . $file)) {
            throw new RuntimeException('Не удалось скопировать файл: ' . $file);
        }
        $copied++;
    }

    if ($github && is_dir($root . '/.github')) {
        $target = $temp . '/.github';
        if (!is_dir($target) && !@mkdir($target, 0775, true) && !is_dir($target)) {
            throw new RuntimeException('Не удалось создать каталог: .github');
        }
        $copied += copyTree($root . '/.github', $target, '.github');
    }

    // Каталог storage: структура и защита, но без кэшей и бэкапов.
    foreach (['', '/cache', '/keys', '/logs', '/backups'] as $sub) {
        $dir = $temp . '/storage' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Не удалось создать каталог: storage' . $sub);
        }
        if (!is_file($dir . '/.gitkeep')) {
            if (file_put_contents($dir . '/.gitkeep', '') === false) {
                throw new RuntimeException('Не удалось записать файл: storage' . $sub . '/.gitkeep');
            }
        }
    }
    if (is_file($root . '/storage/.htaccess') && !@copy($root . '/storage/.htaccess', $temp . '/storage/.htaccess')) {
        throw new RuntimeException('Не удалось скопировать файл: storage/.htaccess');
    }
    if (is_file($root . '/public/uploads/.htaccess') && !@copy($root . '/public/uploads/.htaccess', $temp . '/public/uploads/.htaccess')) {
        throw new RuntimeException('Не удалось скопировать файл: public/uploads/.htaccess');
    }

    if (!$keepDev && !$noVendor) {
        $lock = json_decode((string) @file_get_contents($root . '/composer.lock'), true);
        $devPackages = is_array($lock) ? array_column($lock['packages-dev'] ?? [], 'name') : [];

        // Перегенерировать автозагрузчик без dev-пакетов (офлайн, без скачиваний).
        // Сбой Composer прерывает сборку: пакеты разработки ещё не удалены.
        $cwd = getcwd();
        if ($cwd === false || !chdir($temp)) {
            throw new RuntimeException('Не удалось перейти в каталог сборки для Composer.');
        }
        $dumpOutput = [];
        $dumpCode = 0;
        try {
            @exec('composer dump-autoload --no-dev --optimize --no-interaction 2>&1', $dumpOutput, $dumpCode);
        } finally {
            chdir($cwd);
        }
        if ($dumpCode !== 0) {
            throw new RuntimeException(
                'Не удалось перегенерировать автозагрузчик без dev-пакетов (код ' . $dumpCode . '):'
                . "\n" . implode("\n", $dumpOutput)
            );
        }
        if (!is_file($temp . '/vendor/autoload.php')) {
            throw new RuntimeException('После работы Composer не найден vendor/autoload.php.');
        }

        foreach ($devPackages as $name) {
            $path = $temp . '/vendor/' . str_replace('/', DIRECTORY_SEPARATOR, (string) $name);
            if (is_dir($path)) {
                removeTree($path);
                $removedDev++;
            }
        }

        foreach (glob($temp . '/vendor/bin/phpunit*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($temp . '/vendor/bin/phpstan*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($temp . '/vendor/bin/php-parse*') ?: [] as $file) {
            @unlink($file);
        }
    }

    // Сборка идёт во временный файл рядом с итоговым: при сбое итоговый путь
    // не появляется, а временный удаляется в catch ниже.
    $tmpZip = $out . '.build-' . bin2hex(random_bytes(4)) . '.zip';
    $zip = new ZipArchive();
    $open = @$zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    if ($open !== true) {
        throw new RuntimeException('Не удалось создать архив: ' . $out . ' (код ' . (string) $open . ')');
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS)
    );

    $addFailed = false;
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }

        $absolute = $file->getPathname();
        $relative = str_replace('\\', '/', substr($absolute, strlen($temp) + 1));

        if (!$zip->addFile($absolute, ($prefix !== '' ? $prefix . '/' : '') . $relative)) {
            $addFailed = true;
            break;
        }
        $files++;
    }

    $closed = $zip->close();
    unset($zip);

    if ($addFailed) {
        throw new RuntimeException('Не удалось добавить все файлы в архив: ' . $out);
    }
    if (!$closed) {
        throw new RuntimeException('Не удалось записать архив: ' . $out);
    }

    verifyReleaseArchive($tmpZip, $prefix, !$noVendor);

    if (is_file($out) && !@unlink($out)) {
        throw new RuntimeException('Не удалось заменить существующий архив: ' . $out);
    }
    if (!@rename($tmpZip, $out)) {
        throw new RuntimeException('Не удалось сохранить архив: ' . $out);
    }
    $tmpZip = '';
} catch (Throwable $e) {
    if ($tmpZip !== '' && is_file($tmpZip)) {
        @unlink($tmpZip);
    }
    removeTree($temp);
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

removeTree($temp);

$size = is_file($out) ? (int) filesize($out) : 0;

echo 'Архив: ' . $out . PHP_EOL;
echo 'Размер: ' . round($size / 1048576, 1) . ' МБ, файлов: ' . $files . PHP_EOL;
echo 'Скопировано исходных файлов: ' . $copied . PHP_EOL;
if (!$keepDev && !$noVendor) {
    echo 'Удалено dev-пакетов: ' . $removedDev . PHP_EOL;
}

if ($noVendor) {
    echo $github
        ? 'Архив без vendor: после распаковки выполните composer install (dev-пакеты нужны для тестов и CI)' . PHP_EOL
        : 'Архив без vendor: после распаковки выполните composer install --no-dev' . PHP_EOL;
}
