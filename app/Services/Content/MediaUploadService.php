<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Models\Media;
use App\Services\Images\ImageProcessor;

/**
 * Загрузка изображения в медиатеку: общая операция для админки и плагинов.
 *
 * Проверка файла и конвертация — ImageProcessor, запись в таблицу media —
 * Media. Хук media.uploaded вызывают контроллеры после успешной загрузки.
 */
final class MediaUploadService
{
    public function __construct(
        private readonly Media $media,
        private readonly ImageProcessor $images,
    ) {
    }

    /**
     * @param array<string, mixed> $file элемент $_FILES
     * @return array{id:int,path:string,width:int,height:int,bytes:int,mime:string}
     * @throws \App\Services\Images\UploadException
     * @throws \Throwable
     */
    public function upload(array $file, ?int $userId, string $purpose = 'post'): array
    {
        $image = $this->images->storeUpload($file);

        $id = $this->media->create([
            'disk' => 'local',
            'purpose' => $purpose,
            'user_id' => $userId,
            'path' => $image['path'],
            'mime' => $image['mime'],
            'width' => $image['width'],
            'height' => $image['height'],
            'bytes' => $image['bytes'],
        ]);

        return ['id' => $id] + $image;
    }
}
