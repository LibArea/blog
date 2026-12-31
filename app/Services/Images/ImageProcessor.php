<?php

declare(strict_types=1);

namespace App\Services\Images;

use App\Services\Settings\TypedSettings;

/**
 * Обработка изображений при загрузке:
 *  - конвертация в WebP (современный сжатый формат),
 *  - ресайз с сохранением пропорций (варианты 480 / 1024 / 1600 px),
 *  - учёт EXIF-ориентации (фото с телефонов не будут «лежать»).
 *
 * Именование: базовый файл — самый крупный вариант (`<hash>.webp`),
 * остальные — `<hash>-480.webp`, `<hash>-1024.webp`.
 *
 * Проверка загрузки — UploadGuard, операции GD — GdTransformer,
 * пути и готовые варианты — ImageFiles.
 */
final class ImageProcessor
{
    /** Доступные ширины вариантов (по возрастанию). */
    public const WIDTHS = [480, 1024, 1600];

    /** Максимальный размер файла по умолчанию, байт. */
    public const MAX_BYTES = UploadGuard::MAX_BYTES;

    /** Сторона квадратного аватара и его маленькой версии. */
    public const AVATAR_SIZE = 512;
    public const AVATAR_SMALL = 96;

    private const DEFAULT_QUALITY = 82;

    private readonly UploadGuard $guard;

    private readonly GdTransformer $gd;

    public function __construct(
        private readonly TypedSettings $settings,
        ?UploadGuard $guard = null,
        ?GdTransformer $gd = null,
    ) {
        $this->guard = $guard ?? new UploadGuard($settings);
        $this->gd = $gd ?? new GdTransformer();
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
        $this->guard->assertUpload($file);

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
        $this->guard->assertUpload($file);

        return $this->convertAvatar($file['tmp_name'], $userId);
    }

    /**
     * Переобработать существующий файл (для миграции старых изображений).
     *
     * @return array{path:string,width:int,height:int,bytes:int,mime:string}
     */
    public function processFile(string $absPath, ?string $dir = null): array
    {
        if (!is_file($absPath)) {
            throw new UploadException('Файл не найден.');
        }
        if (filesize($absPath) > self::MAX_BYTES * 2) {
            throw new UploadException('Файл слишком большой для переобработки.');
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
        $meta = $this->gd->probe($source);

        // Анимированный GIF конвертировать нельзя: GD оставит только первый кадр.
        if ($meta['mime'] === 'image/gif' && $this->gd->isAnimatedGif($source)) {
            return $this->storeOriginal($source, $meta['width'], $meta['height'], 'image/gif', 'gif', $dir);
        }

        $src = $this->gd->open($source);
        $src = $this->gd->normalize($src);
        $src = $this->gd->applyExifOrientation($src, $meta['mime'], $source);

        $w = imagesx($src);
        $h = imagesy($src);

        $rel = ImageFiles::resolveDir($dir);
        $abs = ImageFiles::ensureDir($rel);

        $base = bin2hex(random_bytes(8));
        $maxWidth = min($w, self::WIDTHS[count(self::WIDTHS) - 1]);

        $baseImg = $this->gd->resize($src, $maxWidth);
        $baseName = $base . '.webp';
        if (!imagewebp($baseImg, $abs . '/' . $baseName, $this->quality())) {
            throw new UploadException('Не удалось сохранить изображение.');
        }
        $baseW = imagesx($baseImg);
        $baseH = imagesy($baseImg);
        imagedestroy($baseImg);

        // Дополнительные варианты (только если исходник шире).
        foreach (self::WIDTHS as $width) {
            if ($width >= $maxWidth) {
                continue;
            }
            $variant = $this->gd->resize($src, $width);
            imagewebp($variant, $abs . '/' . $base . '-' . $width . '.webp', $this->quality());
            imagedestroy($variant);
        }

        imagedestroy($src);

        $basePath = $rel . '/' . $baseName;
        $bytes = (int) @filesize($abs . '/' . $baseName);

        return [
            'path' => $basePath,
            'width' => $baseW,
            'height' => $baseH,
            'bytes' => $bytes,
            'mime' => 'image/webp',
        ];
    }

    /**
     * Квадратный аватар: центр кропа, WebP 512 и 96.
     *
     * @return array{path:string,width:int,height:int,bytes:int,mime:string}
     */
    private function convertAvatar(string $source, int $userId): array
    {
        $meta = $this->gd->probe($source);

        $src = $this->gd->open($source);
        $src = $this->gd->normalize($src);
        $src = $this->gd->applyExifOrientation($src, $meta['mime'], $source);

        $w = imagesx($src);
        $h = imagesy($src);
        $side = min($w, $h);
        $x = (int) (($w - $side) / 2);
        $y = (int) (($h - $side) / 2);

        $square = imagecreatetruecolor($side, $side);
        imagealphablending($square, false);
        imagesavealpha($square, true);
        $transparent = imagecolorallocatealpha($square, 0, 0, 0, 127);
        if ($transparent === false) {
            throw new UploadException('Не удалось выделить цвет изображения.');
        }
        imagefilledrectangle($square, 0, 0, $side, $side, $transparent);
        imagecopy($square, $src, 0, 0, $x, $y, $side, $side);
        imagedestroy($src);

        $rel = 'uploads/users/avatars/' . $userId;
        $abs = ImageFiles::ensureDir($rel);

        $base = bin2hex(random_bytes(8));
        $main = $this->gd->resize($square, self::AVATAR_SIZE);
        $baseName = $base . '.webp';
        if (!imagewebp($main, $abs . '/' . $baseName, $this->quality())) {
            throw new UploadException('Не удалось сохранить изображение.');
        }
        $width = imagesx($main);
        $height = imagesy($main);
        imagedestroy($main);

        $small = $this->gd->resize($square, self::AVATAR_SMALL);
        imagewebp($small, $abs . '/' . $base . '-' . self::AVATAR_SMALL . '.webp', $this->quality());
        imagedestroy($small);
        imagedestroy($square);

        $path = $rel . '/' . $baseName;

        return [
            'path' => $path,
            'width' => $width,
            'height' => $height,
            'bytes' => (int) @filesize($abs . '/' . $baseName),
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
        $rel = ImageFiles::resolveDir($dir);
        $abs = ImageFiles::ensureDir($rel);

        $name = bin2hex(random_bytes(8)) . '.' . $ext;
        if (!@copy($source, $abs . '/' . $name)) {
            throw new UploadException('Не удалось сохранить изображение.');
        }

        return [
            'path' => $rel . '/' . $name,
            'width' => $width,
            'height' => $height,
            'bytes' => (int) @filesize($abs . '/' . $name),
            'mime' => $mime,
        ];
    }

    /** Качество WebP (настройка media.quality). */
    private function quality(): int
    {
        try {
            return $this->settings->number('media.quality', 40, 95);
        } catch (\Throwable) {
            return self::DEFAULT_QUALITY;
        }
    }

    /**
     * URL варианта изображения под нужную ширину (с ведущим «/»).
     *
     * @see ImageFiles::variantPath()
     */
    public static function variantPath(string $path, int $width): string
    {
        return ImageFiles::variantPath($path, $width);
    }

    /**
     * Размеры варианта картинки: ширина и высота в пикселях.
     *
     * @return array{width: int, height: int}|null
     */
    public static function variantSize(string $path, int $width = 1600): ?array
    {
        return ImageFiles::variantSize($path, $width);
    }

    /** Строка для атрибута srcset (или пустая, если вариантов нет). */
    public static function srcset(string $path): string
    {
        return ImageFiles::srcset($path);
    }

    /** Удалить файл и все его варианты (-480, -1024, ...). */
    public static function deleteFiles(string $path): void
    {
        ImageFiles::deleteFiles($path);
    }
}
