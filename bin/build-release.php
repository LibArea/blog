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
 * С `--github` в архив попадают tests/, phpunit.xml(.dist), phpstan*, .github
 * и .gitignore, а vendor — нет; обычный архив их не содержит.
 *
 * В обычный архив не попадают: .env, tests/, phpstan*, phpunit.xml, .github,
 * кэши и бэкапы storage/, загруженные файлы. Dev-пакеты из vendor
 * удаляются, автозагрузчик перегенерируется без них.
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

if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0775, true);
}

/**
 * Копирует каталог, пропуская служебные и пользовательские файлы.
 */
function copyTree(string $src, string $dst, string $rel): int
{
    $count = 0;
    $skipDirs = ['.git', '.github', '.idea', '.vscode', '.osp', '.phpunit.cache', 'node_modules'];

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
            if ($path === 'public/uploads') {
                @mkdir($to, 0775, true);
                continue;
            }
            @mkdir($to, 0775, true);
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

        if (@copy($from, $to)) {
            $count++;
        }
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

$temp = sys_get_temp_dir() . '/myblog-release-' . bin2hex(random_bytes(4));
mkdir($temp, 0775, true);

$copied = 0;

$sourceDirs = ['app', 'bin', 'config', 'db', 'docs', 'plugins', 'public', 'routes', 'themes'];
if (!$noVendor) {
    $sourceDirs[] = 'vendor';
}
if ($github) {
    $sourceDirs[] = 'tests';
}

foreach ($sourceDirs as $dir) {
    @mkdir($temp . '/' . $dir, 0775, true);
    $copied += copyTree($root . '/' . $dir, $temp . '/' . $dir, $dir);
}

$rootFiles = ['composer.json', 'composer.lock', 'console', '.env.example', '.htaccess', 'README.md', 'README.ru.md', 'LICENSE', 'CHANGELOG.md', 'SECURITY.md', 'VERSION'];
if ($github) {
    $rootFiles = array_merge($rootFiles, [
        '.gitignore', '.gitattributes', '.php-cs-fixer.dist.php', 'phpstan.neon', 'phpstan-baseline.neon', 'phpunit.xml', 'phpunit.xml.dist',
    ]);
}

foreach ($rootFiles as $file) {
    if (is_file($root . '/' . $file)) {
        @copy($root . '/' . $file, $temp . '/' . $file);
        $copied++;
    }
}

if ($github && is_dir($root . '/.github')) {
    @mkdir($temp . '/.github', 0775, true);
    $copied += copyTree($root . '/.github', $temp . '/.github', '.github');
}

// Каталог storage: структура и защита, но без кэшей и бэкапов.
foreach (['', '/cache', '/keys', '/logs', '/backups'] as $sub) {
    $dir = $temp . '/storage' . $sub;
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    if (!is_file($dir . '/.gitkeep')) {
        file_put_contents($dir . '/.gitkeep', '');
    }
}
if (is_file($root . '/storage/.htaccess')) {
    @copy($root . '/storage/.htaccess', $temp . '/storage/.htaccess');
}
if (!is_file($temp . '/public/uploads/.gitkeep')) {
    file_put_contents($temp . '/public/uploads/.gitkeep', '');
}
if (is_file($root . '/public/uploads/.htaccess')) {
    @copy($root . '/public/uploads/.htaccess', $temp . '/public/uploads/.htaccess');
}

$removedDev = 0;

if (!$keepDev && !$noVendor) {
    $lock = json_decode((string) @file_get_contents($root . '/composer.lock'), true);
    $devPackages = is_array($lock) ? array_column($lock['packages-dev'] ?? [], 'name') : [];

    // Перегенерировать автозагрузчик без dev-пакетов (офлайн, без скачиваний).
    $cwd = getcwd();
    chdir($temp);
    @exec('composer dump-autoload --no-dev --optimize --no-interaction 2>&1', $dumpOutput, $dumpCode);
    chdir($cwd);

    foreach ($devPackages as $name) {
        $path = $temp . '/vendor/' . str_replace('/', DIRECTORY_SEPARATOR, $name);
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

// Упаковка.
$zip = new ZipArchive();
if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Не удалось создать архив: $out\n");
    removeTree($temp);
    exit(1);
}

$files = 0;
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS)
);

foreach ($iterator as $file) {
    if (!$file->isFile()) {
        continue;
    }

    $absolute = $file->getPathname();
    $relative = str_replace('\\', '/', substr($absolute, strlen($temp) + 1));

    if ($zip->addFile($absolute, ($prefix !== '' ? $prefix . '/' : '') . $relative)) {
        $files++;
    }
}

$zip->close();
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
