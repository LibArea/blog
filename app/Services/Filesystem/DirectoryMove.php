<?php

declare(strict_types=1);

namespace App\Services\Filesystem;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Перенос распакованного каталога в место назначения.
 *
 * На Windows `rename()` сразу после распаковки ZIP падает с «Отказано
 * в доступе»: PHP помнит устаревшие сведения о каталоге. Поэтому сначала
 * сбрасывается stat-кэш, а если переименование всё равно не удалось
 * (другая ФС, занятые дескрипторы) — каталог копируется и удаляется.
 */
final class DirectoryMove
{
    public static function to(string $source, string $target): bool
    {
        if (!is_dir($source)) {
            return false;
        }

        if (is_dir($target) || is_file($target)) {
            return false;
        }

        clearstatcache(true, $source);

        if (@rename($source, $target)) {
            return true;
        }

        if (!self::copy($source, $target)) {
            return false;
        }

        self::remove($source);

        return true;
    }

    private static function copy(string $source, string $target): bool
    {
        if (!@mkdir($target, 0775, true) && !is_dir($target)) {
            return false;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($items as $item) {
            $relative = substr($item->getPathname(), strlen($source) + 1);
            $destination = $target . '/' . $relative;

            if ($item->isDir() && !$item->isLink()) {
                if (!is_dir($destination) && !@mkdir($destination, 0775, true) && !is_dir($destination)) {
                    return false;
                }

                continue;
            }

            if (!@copy($item->getPathname(), $destination)) {
                return false;
            }
        }

        return true;
    }

    private static function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($dir);
    }
}
