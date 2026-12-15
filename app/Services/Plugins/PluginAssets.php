<?php

declare(strict_types=1);

namespace App\Services\Plugins;

/**
 * Безопасное разрешение и адресация статики плагинов.
 *
 * Файлы лежат в объявленной в манифесте папке `assets`; допускаются
 * вложенные подпапки (например, js/modules/, img/, fonts/).
 */
final class PluginAssets
{
    /** Максимум сегментов пути, включая имя файла. */
    public const MAX_SEGMENTS = 6;

    /**
     * Разобрать относительный путь на сегменты.
     *
     * Возвращает null для пустого пути, выхода за пределы папки,
     * служебных сегментов и недопустимых символов.
     *
     * @return list<string>|null
     */
    public static function parsePath(string $path): ?array
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');
        if ($path === '' || str_ends_with($path, '/')) {
            return null;
        }

        $segments = explode('/', $path);
        if (count($segments) > self::MAX_SEGMENTS) {
            return null;
        }

        foreach ($segments as $segment) {
            if (
                $segment === ''
                || $segment === '.'
                || $segment === '..'
                || str_starts_with($segment, '.')
                || !preg_match('/^[A-Za-z0-9._-]{1,120}$/', $segment)
            ) {
                return null;
            }
        }

        return $segments;
    }

    /**
     * Абсолютный путь к существующему файлу внутри assets плагина.
     *
     * @param array<string, mixed> $manifest
     */
    public static function resolve(array $manifest, string $path): ?string
    {
        $folder = $manifest['assets'] ?? null;
        $dir = $manifest['dir'] ?? null;
        if (!is_string($dir) || $dir === '' || !is_string($folder) || $folder === '') {
            return null;
        }

        $segments = self::parsePath($path);
        if ($segments === null) {
            return null;
        }

        $base = realpath(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . trim($folder, '/\\'));
        if ($base === false || !is_dir($base)) {
            return null;
        }

        $file = realpath($base . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments));
        if (
            $file === false
            || !is_file($file)
            || !str_starts_with($file, $base . DIRECTORY_SEPARATOR)
        ) {
            return null;
        }

        return $file;
    }

    /**
     * Публичный URL статики плагина с версией файла (filemtime).
     *
     * Небезопасный путь не попадает в URL и не ищется на диске.
     *
     * @param array<string, mixed>|null $manifest
     */
    public static function url(string $slug, string $path, ?array $manifest = null): string
    {
        $segments = self::parsePath($path);
        if ($segments === null) {
            return '';
        }

        $url = '/plugin/' . rawurlencode($slug) . '/assets/'
            . implode('/', array_map('rawurlencode', $segments));

        if ($manifest !== null) {
            $file = self::resolve($manifest, $path);
            if ($file !== null) {
                $url .= '?v=' . filemtime($file);
            }
        }

        return $url;
    }
}
