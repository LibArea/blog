<?php

declare(strict_types=1);

namespace App\Services\System;

/**
 * Очистка файлового кэша: страниц, шаблонов Twig и (по желанию) маршрутов.
 *
 * Работает только внутри storage/cache; загрузки, логи и бэкапы не трогает.
 */
final class CacheCleaner
{
    /** Каталоги кэша в порядке очистки. */
    public const DIRS = ['pages', 'twig', 'routes'];

    /**
     * @return array<string, array{files: int, bytes: int}>
     */
    public static function stats(): array
    {
        $result = [];
        foreach (self::DIRS as $dir) {
            $path = self::path($dir);
            $files = 0;
            $bytes = 0;
            if (is_dir($path)) {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
                );
                foreach ($iterator as $file) {
                    if ($file->isFile()) {
                        $files++;
                        $bytes += (int) $file->getSize();
                    }
                }
            }
            $result[$dir] = ['files' => $files, 'bytes' => $bytes];
        }

        return $result;
    }

    /**
     * @return array{files: int, bytes: int, dirs: list<string>}
     */
    public static function clear(bool $withRoutes = false): array
    {
        $totalFiles = 0;
        $totalBytes = 0;
        $cleared = [];

        $dirs = $withRoutes ? self::DIRS : ['pages', 'twig'];

        foreach ($dirs as $dir) {
            $path = self::path($dir);
            if (!is_dir($path)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($iterator as $item) {
                if ($item->isFile()) {
                    $totalFiles++;
                    $totalBytes += (int) $item->getSize();
                    @unlink($item->getPathname());
                } elseif ($item->isDir()) {
                    @rmdir($item->getPathname());
                }
            }

            // Каталог должен остаться: Twig и кэш страниц пишут в него.
            if (!is_dir($path)) {
                @mkdir($path, 0775, true);
            }

            $cleared[] = $dir;
        }

        return ['files' => $totalFiles, 'bytes' => $totalBytes, 'dirs' => $cleared];
    }

    private static function path(string $dir): string
    {
        return dirname(__DIR__, 3) . '/storage/cache/' . $dir;
    }
}
