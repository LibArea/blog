<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Контрольные суммы файлов плагинов (`storage/plugin-lock.json`).
 *
 * Файл фиксирует состояние плагина на момент установки. Проверка показывает,
 * какие файлы изменились, пропали или появились после — полезно, чтобы заметить
 * подмену кода на диске. Это не подпись издателя: ключей в проекте нет.
 */
final class PluginLock
{
    public const FILE = 'plugin-lock.json';

    public static function lockPath(string $root): string
    {
        return rtrim($root, '/\\') . '/storage/' . self::FILE;
    }

    /** Запомнить хеши файлов плагина. */
    public static function snapshot(string $root, string $slug, string $dir, string $version = ''): void
    {
        $lock = self::read($root);

        $lock[$slug] = [
            'version' => $version,
            'created_at' => date('c'),
            'files' => self::hashes($dir),
        ];

        self::write($root, $lock);
    }

    /** Убрать запись удалённого плагина. */
    public static function forget(string $root, string $slug): void
    {
        $lock = self::read($root);

        if (isset($lock[$slug])) {
            unset($lock[$slug]);
            self::write($root, $lock);
        }
    }

    /**
     * Сверить файлы плагина с записанными хешами.
     *
     * @return array{known:bool,ok:bool,changed:list<string>,missing:list<string>,extra:list<string>}
     */
    public static function verify(string $root, string $slug, string $dir): array
    {
        $lock = self::read($root);
        $expected = $lock[$slug]['files'] ?? null;

        if (!is_array($expected)) {
            return ['known' => false, 'ok' => false, 'changed' => [], 'missing' => [], 'extra' => []];
        }

        $actual = self::hashes($dir);

        $changed = [];
        $missing = [];

        foreach ($expected as $path => $hash) {
            if (!isset($actual[$path])) {
                $missing[] = (string) $path;
            } elseif (!hash_equals((string) $hash, (string) $actual[$path])) {
                $changed[] = (string) $path;
            }
        }

        $extra = array_values(array_diff(array_keys($actual), array_keys($expected)));

        return [
            'known' => true,
            'ok' => $changed === [] && $missing === [] && $extra === [],
            'changed' => $changed,
            'missing' => $missing,
            'extra' => $extra,
        ];
    }

    /** @return array<string, mixed> */
    private static function read(string $root): array
    {
        $path = self::lockPath($root);

        if (!is_file($path)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : [];
    }

    /** @param array<string, mixed> $lock */
    private static function write(string $root, array $lock): void
    {
        $path = self::lockPath($root);
        $dir = dirname($path);

        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        @file_put_contents(
            $path,
            json_encode($lock, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
        );
    }

    /** @return array<string, string> относительный путь => sha256 */
    private static function hashes(string $dir): array
    {
        $result = [];

        if (!is_dir($dir)) {
            return $result;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || !$file->isReadable()) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));

            // Служебные каталоги разработчика в хеши не входят.
            if (str_starts_with($relative, '.git/') || str_contains($relative, '/.git/')) {
                continue;
            }

            $result[$relative] = (string) hash_file('sha256', $file->getPathname());
        }

        ksort($result);

        return $result;
    }
}
