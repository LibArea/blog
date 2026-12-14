<?php

declare(strict_types=1);

namespace App\Services\Images;

/**
 * Обработка изображений при загрузке:
 *  - конвертация в WebP (современный сжатый формат),
 *  - ресайз с сохранением пропорций (варианты 480 / 1024 / 1600 px),
 *  - учёт EXIF-ориентации (фото с телефонов не будут «лежать»).
 *
 * Именование: базовый файл — самый крупный вариант (`<hash>.webp`),
 * остальные — `<hash>-480.webp`, `<hash>-1024.webp`.
 */
final class ImageProcessor
{
    /** Доступные ширины вариантов (по возрастанию). */
    public const WIDTHS = [480, 1024, 1600];

    /** Максимальный размер файла по умолчанию, байт. */
    public const MAX_BYTES = 12 * 1024 * 1024;

    /** Сторона квадратного аватара и его маленькой версии. */
    public const AVATAR_SIZE = 512;
    public const AVATAR_SMALL = 96;

    /** Предел по пикселям, чтобы не уронить память. */
    private const MAX_PIXELS = 40_000_000;

    private const DEFAULT_QUALITY = 82;

    private readonly string $publicDir;

    public function __construct()
    {
        $this->publicDir = self::publicDir();
    }

    /**
     * Публичная папка проекта — единственное место, где она вычисляется.
     *
     * HLEB_PUBLIC_DIR определяют обе точки входа, но в юнит-тестах её нет,
     * поэтому фолбэк по расположению файла остаётся.
     */
    private static function publicDir(): string
    {
        return defined('HLEB_PUBLIC_DIR')
            ? (string) HLEB_PUBLIC_DIR
            : dirname(__DIR__, 3) . '/public';
    }

    /**
     * Обработать файл из $_FILES.
     *
     * @param array<string, mixed> $file
     * @return array{path:string,width:int,height:int,bytes:int,mime:string}
     * @throws \RuntimeException
     */
    public function storeUpload(array $file, ?string $dir = null): array
    {
        $this->assertUpload($file);

        return $this->convert($file['tmp_name'], $dir);
    }

    /**
     * Загрузить аватар: квадратный кроп, 512 и 96 px, каталог пользователя.
     *
     * @param array<string, mixed> $file
     * @return array{path:string,width:int,height:int,bytes:int,mime:string}
     */
    public function storeAvatar(array $file, int $userId): array
    {
        $this->assertUpload($file);

        return $this->convertAvatar($file['tmp_name'], $userId);
    }

    /**
     * @param array<string, mixed> $file
     * @throws \RuntimeException
     */
    private function assertUpload(array $file): void
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            throw new \RuntimeException('Файл не загружен.');
        }
        $limitMb = self::limitMegabytes();
        if ((int) ($file['size'] ?? 0) > $limitMb * 1024 * 1024) {
            throw new \RuntimeException('Файл больше ' . $limitMb . ' МБ.');
        }
    }

    /**
     * Переобработать существующий файл (для миграции старых изображений).
     *
     * @return array{path:string,width:int,height:int,bytes:int,mime:string}
     */
    public function processFile(string $absPath, ?string $dir = null): array
    {
        if (!is_file($absPath)) {
            throw new \RuntimeException('Файл не найден: ' . $absPath);
        }
        if (filesize($absPath) > self::MAX_BYTES * 2) {
            throw new \RuntimeException('Файл слишком большой для переобработки.');
        }

        return $this->convert($absPath, $dir);
    }

    /**
     * Конвертация + ресайз. Возвращает данные сохранённого (крупного) файла.
     *
     * @return array{path:string,width:int,height:int,bytes:int,mime:string}
     * @throws \RuntimeException
     */
    private function convert(string $source, ?string $dir = null): array
    {
        $info = @getimagesize($source);
        if ($info === false) {
            throw new \RuntimeException('Не удалось прочитать изображение.');
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw new \RuntimeException('Слишком большое разрешение изображения.');
        }

        // Анимированный GIF конвертировать нельзя: GD оставит только первый кадр.
        if ($info['mime'] === 'image/gif' && $this->isAnimatedGif($source)) {
            return $this->storeOriginal($source, (int) $info[0], (int) $info[1], 'image/gif', 'gif', $dir);
        }

        $src = @imagecreatefromstring((string) file_get_contents($source));
        if ($src === false) {
            throw new \RuntimeException('Неподдерживаемый формат изображения.');
        }

        $src = $this->normalize($src);
        $src = $this->applyExifOrientation($src, (string) $info['mime'], $source);

        $w = imagesx($src);
        $h = imagesy($src);

        $rel = $this->resolveDir($dir);
        $abs = $this->publicDir . '/' . $rel;
        if (!is_dir($abs) && !mkdir($abs, 0755, true) && !is_dir($abs)) {
            throw new \RuntimeException('Не удалось создать папку загрузки.');
        }

        $base = bin2hex(random_bytes(8));
        $maxWidth = min($w, self::WIDTHS[count(self::WIDTHS) - 1]);

        $baseImg = $this->resize($src, $maxWidth);
        $baseName = $base . '.webp';
        if (!imagewebp($baseImg, $abs . '/' . $baseName, self::quality())) {
            throw new \RuntimeException('Не удалось сохранить изображение.');
        }
        $baseW = imagesx($baseImg);
        $baseH = imagesy($baseImg);
        imagedestroy($baseImg);

        // Дополнительные варианты (только если исходник шире).
        foreach (self::WIDTHS as $width) {
            if ($width >= $maxWidth) {
                continue;
            }
            $variant = $this->resize($src, $width);
            imagewebp($variant, $abs . '/' . $base . '-' . $width . '.webp', self::quality());
            imagedestroy($variant);
        }

        imagedestroy($src);

        $basePath = $rel . '/' . $baseName;
        $bytes = (int) @filesize($this->publicDir . '/' . $basePath);

        return [
            'path' => $basePath,
            'width' => $baseW,
            'height' => $baseH,
            'bytes' => $bytes,
            'mime' => 'image/webp',
        ];
    }

    /**
     * Каталог загрузки: посты — uploads/posts/ГГГГ/ММ, аватары — uploads/users/avatars/{id}.
     */
    private function resolveDir(?string $dir): string
    {
        if ($dir !== null) {
            $dir = trim($dir, '/');

            if ($dir !== '') {
                return $dir;
            }
        }

        return 'uploads/posts/' . date('Y/m');
    }

    /** Анимированный ли GIF (несколько кадров). */
    private function isAnimatedGif(string $source): bool
    {
        $data = (string) @file_get_contents($source);

        // Блок Graphic Control Extension повторяется на каждый кадр.
        return $data !== '' && substr_count($data, "\x00\x21\xF9\x04") > 1;
    }

    /**
     * Квадратный аватар: центр кропа, WebP 512 и 96.
     *
     * @return array{path:string,width:int,height:int,bytes:int,mime:string}
     */
    private function convertAvatar(string $source, int $userId): array
    {
        $info = @getimagesize($source);
        if ($info === false) {
            throw new \RuntimeException('Не удалось прочитать изображение.');
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw new \RuntimeException('Слишком большое разрешение изображения.');
        }

        $src = @imagecreatefromstring((string) file_get_contents($source));
        if ($src === false) {
            throw new \RuntimeException('Неподдерживаемый формат изображения.');
        }

        $src = $this->normalize($src);
        $src = $this->applyExifOrientation($src, (string) $info['mime'], $source);

        $w = imagesx($src);
        $h = imagesy($src);
        $side = min($w, $h);
        $x = (int) (($w - $side) / 2);
        $y = (int) (($h - $side) / 2);

        $square = imagecreatetruecolor($side, $side);
        imagealphablending($square, false);
        imagesavealpha($square, true);
        $transparent = $this->transparentColor($square);
        imagefilledrectangle($square, 0, 0, $side, $side, $transparent);
        imagecopy($square, $src, 0, 0, $x, $y, $side, $side);
        imagedestroy($src);

        $rel = 'uploads/users/avatars/' . $userId;
        $abs = $this->publicDir . '/' . $rel;
        if (!is_dir($abs) && !mkdir($abs, 0755, true) && !is_dir($abs)) {
            throw new \RuntimeException('Не удалось создать папку загрузки.');
        }

        $base = bin2hex(random_bytes(8));
        $main = $this->resize($square, self::AVATAR_SIZE);
        $baseName = $base . '.webp';
        if (!imagewebp($main, $abs . '/' . $baseName, self::quality())) {
            throw new \RuntimeException('Не удалось сохранить изображение.');
        }
        $width = imagesx($main);
        $height = imagesy($main);
        imagedestroy($main);

        $small = $this->resize($square, self::AVATAR_SMALL);
        imagewebp($small, $abs . '/' . $base . '-' . self::AVATAR_SMALL . '.webp', self::quality());
        imagedestroy($small);
        imagedestroy($square);

        $path = $rel . '/' . $baseName;

        return [
            'path' => $path,
            'width' => $width,
            'height' => $height,
            'bytes' => (int) @filesize($this->publicDir . '/' . $path),
            'mime' => 'image/webp',
        ];
    }

    /**
     * Сохранить файл без перекодирования (анимация GIF и подобное).
     *
     * @return array{path:string,width:int,height:int,bytes:int,mime:string}
     */
    private function storeOriginal(string $source, int $width, int $height, string $mime, string $ext, ?string $dir = null): array
    {
        $rel = $this->resolveDir($dir);
        $abs = $this->publicDir . '/' . $rel;
        if (!is_dir($abs) && !mkdir($abs, 0755, true) && !is_dir($abs)) {
            throw new \RuntimeException('Не удалось создать папку загрузки.');
        }

        $name = bin2hex(random_bytes(8)) . '.' . $ext;
        if (!@copy($source, $abs . '/' . $name)) {
            throw new \RuntimeException('Не удалось сохранить изображение.');
        }

        $path = $rel . '/' . $name;

        return [
            'path' => $path,
            'width' => $width,
            'height' => $height,
            'bytes' => (int) @filesize($abs . '/' . $name),
            'mime' => $mime,
        ];
    }

    /** Лимит размера файла в мегабайтах (настройка media.max_mb). */
    private static function limitMegabytes(): int
    {
        try {
            return \App\Models\Settings::number('media.max_mb', 1, 64);
        } catch (\Throwable) {
            return (int) (self::MAX_BYTES / 1024 / 1024);
        }
    }

    /** Качество WebP (настройка media.quality). */
    private static function quality(): int
    {
        try {
            return \App\Models\Settings::number('media.quality', 40, 95);
        } catch (\Throwable) {
            return self::DEFAULT_QUALITY;
        }
    }

/** Прозрачный цвет для нового холста (0,0,0,127) или исключение. */
    private function transparentColor(\GdImage $img): int
    {
        $color = imagecolorallocatealpha($img, 0, 0, 0, 127);
        if ($color === false) {
            throw new \RuntimeException('Не удалось выделить цвет изображения.');
        }

        return $color;
    }

    /** Привести изображение к truecolor с альфа-каналом. */
    private function normalize(\GdImage $img): \GdImage
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $canvas = imagecreatetruecolor($w, $h);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = $this->transparentColor($canvas);
        imagefilledrectangle($canvas, 0, 0, $w, $h, $transparent);
        imagecopy($canvas, $img, 0, 0, 0, 0, $w, $h);
        imagedestroy($img);

        return $canvas;
    }

    /** Учесть EXIF Orientation (JPEG с камер/телефонов). */
    private function applyExifOrientation(\GdImage $img, string $mime, string $source): \GdImage
    {
        if ($mime !== 'image/jpeg' || !function_exists('exif_read_data')) {
            return $img;
        }

        $exif = @exif_read_data($source);
        $orientation = (int) ($exif['Orientation'] ?? 1);
        $deg = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($deg === 0) {
            return $img;
        }

        $rotated = imagerotate($img, $deg, 0);
        if ($rotated === false) {
            return $img;
        }
        imagedestroy($img);
        imagealphablending($rotated, false);
        imagesavealpha($rotated, true);

        return $rotated;
    }

    /** Ресайз с сохранением пропорций до ширины $targetW (не увеличивает). */
    private function resize(\GdImage $src, int $targetW): \GdImage
    {
        $w = imagesx($src);
        $h = imagesy($src);
        $targetW = min($targetW, $w);
        $targetH = max(1, (int) round($h * ($targetW / $w)));

        $dst = imagecreatetruecolor($targetW, $targetH);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = $this->transparentColor($dst);
        imagefilledrectangle($dst, 0, 0, $targetW, $targetH, $transparent);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $targetW, $targetH, $w, $h);

        return $dst;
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
        $last = self::WIDTHS[count(self::WIDTHS) - 1];
        $parts = [];

        // Меньшие варианты — отдельные файлы с известной шириной.
        foreach (self::WIDTHS as $w) {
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
        foreach (self::WIDTHS as $w) {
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