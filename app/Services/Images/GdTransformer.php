<?php

declare(strict_types=1);

namespace App\Services\Images;

/**
 * Операции GD: чтение, выравнивание, ресайз и альфа-канал.
 */
final class GdTransformer
{
    /** Предел по пикселям, чтобы не уронить память. */
    public const MAX_PIXELS = 40_000_000;

    /**
     * Размеры и тип файла с проверкой предела по пикселям.
     *
     * @return array{width:int,height:int,mime:string}
     * @throws UploadException
     */
    public function probe(string $source): array
    {
        $info = @getimagesize($source);
        if ($info === false) {
            throw new UploadException('Не удалось прочитать изображение.');
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw new UploadException('Слишком большое разрешение изображения.');
        }

        return [
            'width' => (int) $info[0],
            'height' => (int) $info[1],
            'mime' => (string) $info['mime'],
        ];
    }

    /**
     * @throws UploadException
     */
    public function open(string $source): \GdImage
    {
        $image = @imagecreatefromstring((string) file_get_contents($source));
        if ($image === false) {
            throw new UploadException('Неподдерживаемый формат изображения.');
        }

        return $image;
    }

    /** Анимированный ли GIF (несколько кадров). */
    public function isAnimatedGif(string $source): bool
    {
        $data = (string) @file_get_contents($source);

        // Блок Graphic Control Extension повторяется на каждый кадр.
        return $data !== '' && substr_count($data, "\x00\x21\xF9\x04") > 1;
    }

    /** Привести изображение к truecolor с альфа-каналом. */
    public function normalize(\GdImage $img): \GdImage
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
    public function applyExifOrientation(\GdImage $img, string $mime, string $source): \GdImage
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
    public function resize(\GdImage $src, int $targetW): \GdImage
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

    /** Прозрачный цвет для нового холста (0,0,0,127) или исключение. */
    private function transparentColor(\GdImage $img): int
    {
        $color = imagecolorallocatealpha($img, 0, 0, 0, 127);
        if ($color === false) {
            throw new UploadException('Не удалось выделить цвет изображения.');
        }

        return $color;
    }
}
