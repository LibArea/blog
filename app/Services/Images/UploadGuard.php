<?php

declare(strict_types=1);

namespace App\Services\Images;

use App\Services\Http\PayloadLimit;
use App\Services\Settings\TypedSettings;

/**
 * Проверка файла из `$_FILES` до чтения пикселей.
 */
final class UploadGuard
{
    /** Максимальный размер файла по умолчанию, байт. */
    public const MAX_BYTES = 12 * 1024 * 1024;

    public function __construct(
        private readonly TypedSettings $settings,
    ) {
    }

    /**
     * @param array<string, mixed> $file
     * @throws UploadException
     */
    public function assertUpload(array $file): void
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;

        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new UploadException('Файл больше допустимого размера.');
        }

        if ($error !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            // Запрос отклонён по post_max_size — $_FILES пуст; сообщаем о размере, а не «не загружен».
            $length = PayloadLimit::contentLength($_SERVER['CONTENT_LENGTH'] ?? null);
            if ($length !== null && PayloadLimit::exceedsPostMaxSize($length)) {
                throw new UploadException('Файл больше допустимого размера.');
            }

            throw new UploadException('Файл не загружен.');
        }

        $limitMb = $this->limitMegabytes();
        if ((int) ($file['size'] ?? 0) > $limitMb * 1024 * 1024) {
            throw new UploadException('Файл больше ' . $limitMb . ' МБ.');
        }
    }

    /** Лимит размера файла в мегабайтах (настройка media.max_mb). */
    private function limitMegabytes(): int
    {
        try {
            return $this->settings->number('media.max_mb', 1, 64);
        } catch (\Throwable) {
            return (int) (self::MAX_BYTES / 1024 / 1024);
        }
    }
}
