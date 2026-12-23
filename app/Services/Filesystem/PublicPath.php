<?php

declare(strict_types=1);

namespace App\Services\Filesystem;

/**
 * Публичная папка приложения (DocumentRoot).
 *
 * В веб-запросе и консоли путь задаёт своя константа APP_PUBLIC_DIR
 * (определяется в public/index.php и console); в юнит-тестах её нет —
 * берётся public/ проекта. Раньше здесь использовалась константа фреймворка
 * HLEB_PUBLIC_DIR.
 */
final class PublicPath
{
    public static function dir(): string
    {
        if (defined('APP_PUBLIC_DIR')) {
            return (string) APP_PUBLIC_DIR;
        }

        return dirname(__DIR__, 3) . '/public';
    }
}
