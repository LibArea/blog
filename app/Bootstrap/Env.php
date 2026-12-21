<?php

declare(strict_types=1);

namespace App\Bootstrap;

/**
 * Минимальная загрузка переменных окружения из .env (без зависимостей).
 *
 * Формат: KEY=VALUE, строки с # — комментарии, значения можно брать
 * в одинарные или двойные кавычки. Уже заданные переменные окружения
 * не перезаписываются — приоритет у реального окружения сервера.
 *
 * Подключается в public/index.php до старта фреймворка.
 */
final class Env
{
    public static function load(string $file): void
    {
        if (!is_file($file) || !is_readable($file)) {
            return;
        }

        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            if ($key === '' || getenv($key) !== false) {
                continue;
            }

            $value = trim($value);
            $length = strlen($value);
            if ($length >= 2 && $value[0] === '"' && $value[$length - 1] === '"') {
                $value = stripcslashes(substr($value, 1, -1));
            } elseif ($length >= 2 && $value[0] === "'" && $value[$length - 1] === "'") {
                $value = substr($value, 1, -1);
            }

            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }

    /** Включён ли режим отладки (переменная APP_DEBUG). */
    public static function debug(): bool
    {
        return filter_var(getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOL);
    }
}
