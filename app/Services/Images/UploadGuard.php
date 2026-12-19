<?php

declare(strict_types=1);

namespace App\Services\Images;

/**
 * Проверка файла из `$_FILES` до чтения пикселей.
 */
final class UploadGuard
{
    /** Максимальный размер файла по умолчанию, байт. */
    public const MAX_BYTES = 12 * 1024 * 1024;

    /**
     * @param array<string, mixed> $file
     * @throws UploadException
     */
    public function assertUpload(array $file): void
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            throw new UploadException('Файл не загружен.');
        }

        $limitMb = self::limitMegabytes();
        if ((int) ($file['size'] ?? 0) > $limitMb * 1024 * 1024) {
            throw new UploadException('Файл больше ' . $limitMb . ' МБ.');
        }
    }

    /** Лимит размера файла в мегабайтах (настройка media.max_mb). */
    private static function limitMegabytes(): int
    {
        try {
            return \App\Repositories\SettingsLocator::get()->number('media.max_mb', 1, 64);
        } catch (\Throwable) {
            return (int) (self::MAX_BYTES / 1024 / 1024);
        }
    }
}
