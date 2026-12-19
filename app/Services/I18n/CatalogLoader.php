<?php

declare(strict_types=1);

namespace App\Services\I18n;

/**
 * Загрузчик каталогов переводов.
 *
 * Ядро хранит словари по доменам в `app/Lang/{locale}/*.php` (файлы
 * подключаются по алфавиту). Одиночный файл `app/Lang/{locale}.php` тоже
 * поддерживается для совместимости.
 *
 * Плагины читаются так же: `plugins/{slug}/lang/{locale}.php` и/или
 * `plugins/{slug}/lang/{locale}/*.php`; ключи получают префикс
 * `plugin.{slug}.`.
 */
final class CatalogLoader
{
    /** @return array<string, mixed> */
    public static function loadCore(string $locale): array
    {
        if (preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $locale) !== 1) {
            return [];
        }

        $base = dirname(__DIR__, 3) . '/app/Lang';

        return self::loadPath($base . '/' . $locale . '.php', $base . '/' . $locale);
    }

    /** @return array<string, mixed> */
    public static function loadPlugin(string $slug, string $locale): array
    {
        if (preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $slug) !== 1
            || preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $locale) !== 1) {
            return [];
        }

        $base = dirname(__DIR__, 3) . '/plugins/' . $slug . '/lang';
        $raw = self::loadPath($base . '/' . $locale . '.php', $base . '/' . $locale);

        $messages = [];
        foreach ($raw as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }
            $messages['plugin.' . $slug . '.' . ltrim($key, '.')] = $value;
        }

        return $messages;
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadPath(string $file, string $directory): array
    {
        $messages = [];

        if (is_file($file)) {
            $data = self::readArray($file);
            if ($data !== []) {
                $messages = array_merge($messages, $data);
            }
        }

        if (is_dir($directory)) {
            $files = glob($directory . '/*.php') ?: [];
            sort($files, SORT_STRING);
            foreach ($files as $part) {
                if (!is_file($part)) {
                    continue;
                }
                $data = self::readArray($part);
                if ($data !== []) {
                    $messages = array_merge($messages, $data);
                }
            }
        }

        return $messages;
    }

    /** @return array<string, mixed> */
    private static function readArray(string $file): array
    {
        try {
            $data = require $file;
        } catch (\Throwable) {
            return [];
        }

        if (!is_array($data)) {
            return [];
        }

        $messages = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && $key !== '') {
                $messages[$key] = $value;
            }
        }

        return $messages;
    }
}
