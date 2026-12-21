<?php

declare(strict_types=1);

namespace App\Services\Images;

/**
 * Пути загрузок, готовые варианты и адреса изображений.
 *
 * Публичная папка вычисляется только здесь: HLEB_PUBLIC_DIR определяют обе
 * точки входа, но в юнит-тестах её нет, поэтому остаётся фолбэк по расположению.
 */
final class ImageFiles
{
    public static function publicDir(): string
    {
        return defined('HLEB_PUBLIC_DIR')
            ? (string) HLEB_PUBLIC_DIR
            : dirname(__DIR__, 3) . '/public';
    }

    /**
     * Каталог загрузки: посты — uploads/posts/ГГГГ/ММ, аватары — uploads/users/avatars/{id}.
     */
    public static function resolveDir(?string $dir): string
    {
        if ($dir !== null) {
            $dir = str_replace('\\', '/', trim($dir));
            $dir = trim((string) preg_replace('#/+#', '/', $dir), '/');

            if ($dir !== '') {
                self::assertAllowedDir($dir);

                return $dir;
            }
        }

        return 'uploads/posts/' . date('Y/m');
    }

    /**
     * Создать каталог загрузки и вернуть абсолютный путь.
     *
     * @throws UploadException
     */
    public static function ensureDir(string $rel): string
    {
        self::assertAllowedDir($rel);

        $abs = self::publicDir() . '/' . $rel;
        if (!is_dir($abs) && !mkdir($abs, 0755, true) && !is_dir($abs)) {
            throw new UploadException('Не удалось создать папку загрузки.');
        }

        // Последняя страховка: созданный каталог должен лежать внутри
        // public/uploads, даже если проверка выше что-то пропустила.
        $publicReal = realpath(self::publicDir());
        $absReal = realpath($abs);
        if ($publicReal !== false && $absReal !== false) {
            $base = rtrim(str_replace('\\', '/', $publicReal), '/') . '/uploads/';
            $actual = str_replace('\\', '/', $absReal) . '/';
            $inside = DIRECTORY_SEPARATOR === '\\'
                ? str_starts_with(strtolower($actual), strtolower($base))
                : str_starts_with($actual, $base);

            if (!$inside) {
                throw new UploadException('Недопустимый каталог загрузки.');
            }
        }

        return $abs;
    }

    /**
     * Каталог загрузки допустим, только если это путь внутри uploads/
     * без перехода вверх: вызовы приходят в том числе из плагинов.
     *
     * @throws UploadException
     */
    private static function assertAllowedDir(string $rel): void
    {
        if (str_contains($rel, "\0")
            || preg_match('#(^|/)\.\.?(/|$)#', $rel) === 1
            || preg_match('#^uploads/[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$#', $rel) !== 1
        ) {
            throw new UploadException('Недопустимый каталог загрузки.');
        }
    }

    /**
     * URL варианта изображения под нужную ширину (с ведущим «/»).
     * Для файлов не-.webp (старые) или отсутствующих вариантов вернёт оригинал.
     */
    public static function variantPath(string $path, int $width): string
    {
        $path = ltrim($path, '/');

        if (!str_ends_with($path, '.webp')) {
            return '/' . $path;
        }

        $publicDir = self::publicDir();
        $candidates = array_merge([$width], $width <= 480 ? [480] : ($width <= 1024 ? [1024, 480] : []));

        foreach ($candidates as $w) {
            $candidate = preg_replace('/\.webp$/', '-' . $w . '.webp', $path);
            if ($candidate !== null && is_file($publicDir . '/' . $candidate)) {
                return '/' . $candidate;
            }
        }

        return '/' . $path;
    }

    /**
     * Размеры варианта картинки: ширина и высота в пикселях.
     *
     * Нужны для атрибутов width/height, чтобы браузер резервировал место
     * и не сдвигал текст при загрузке. null — файла нет или размер не читается.
     *
     * @return array{width: int, height: int}|null
     */
    public static function variantSize(string $path, int $width = 1600): ?array
    {
        static $cache = [];

        $resolved = self::variantPath($path, $width);
        $key = $resolved . '|' . $width;

        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $publicDir = self::publicDir();
        $size = @getimagesize($publicDir . '/' . ltrim($resolved, '/'));
        if (!is_array($size) || (int) $size[0] <= 0 || (int) $size[1] <= 0) {
            return $cache[$key] = null;
        }

        return $cache[$key] = ['width' => (int) $size[0], 'height' => (int) $size[1]];
    }

    /** Строка для атрибута srcset (или пустая, если вариантов нет). */
    public static function srcset(string $path): string
    {
        $path = ltrim($path, '/');
        if (!str_ends_with($path, '.webp')) {
            return '';
        }

        $publicDir = self::publicDir();
        $last = ImageProcessor::WIDTHS[count(ImageProcessor::WIDTHS) - 1];
        $parts = [];

        // Меньшие варианты — отдельные файлы с известной шириной.
        foreach (ImageProcessor::WIDTHS as $w) {
            if ($w >= $last) {
                continue;
            }
            $file = (string) preg_replace('/\.webp$/', '-' . $w . '.webp', $path);
            if (is_file($publicDir . '/' . $file)) {
                $parts[$w] = '/' . $file . ' ' . $w . 'w';
            }
        }

        // Базовый файл — самый крупный, его фактическую ширину читаем из файла.
        $baseAbs = $publicDir . '/' . $path;
        if (is_file($baseAbs)) {
            $size = @getimagesize($baseAbs);
            $width = is_array($size) ? (int) $size[0] : $last;
            $parts[$width] = '/' . $path . ' ' . $width . 'w';
        }

        ksort($parts);

        return implode(', ', $parts);
    }

    /** Удалить файл и все его варианты (-480, -1024, ...). */
    public static function deleteFiles(string $path): void
    {
        $publicDir = self::publicDir();
        $uploads = realpath($publicDir . '/uploads');
        if ($uploads === false) {
            return;
        }

        $prefix = $uploads . DIRECTORY_SEPARATOR;
        $path = ltrim($path, '/');
        // Базовое имя без суффикса варианта, если он есть.
        $base = (string) preg_replace('/-\d+(?=\.\w+$)/', '', $path);

        $candidates = [$path, $base];
        foreach (ImageProcessor::WIDTHS as $w) {
            $candidates[] = (string) preg_replace('/\.webp$/', '-' . $w . '.webp', $base);
        }

        foreach (array_unique($candidates) as $file) {
            $abs = realpath($publicDir . '/' . $file);

            // Только существующий обычный файл внутри uploads: путь может прийти
            // из БД, поэтому проверяем реальный путь, а не строку.
            if ($abs === false || !is_file($abs)) {
                continue;
            }

            $inside = DIRECTORY_SEPARATOR === '\\'
                ? str_starts_with(strtolower($abs), strtolower($prefix))
                : str_starts_with($abs, $prefix);

            if (!$inside) {
                continue;
            }

            @unlink($abs);
        }
    }
}
