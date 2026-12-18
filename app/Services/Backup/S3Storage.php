<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Models\Settings;
use App\Services\Backup\S3\S3Client;
use RuntimeException;
use Throwable;

/**
 * Хранение резервных копий во внешнем S3-совместимом хранилище.
 *
 * Используется BackupService как дополнительный слой: после создания архива
 * локально копия уходит в хранилище (Yandex Object Storage, VK Cloud, SberCloud,
 * Selectel, MinIO и другие). Ротация ведётся отдельно от локальной — у каждого
 * хранилища свой лимит копий.
 *
 * Настройки (раздел «Система» → «Резервное копирование»):
 *   backup.s3_enabled    — включить внешнее хранилище
 *   backup.s3_endpoint   — endpoint хранилища, напр. https://storage.yandexcloud.net
 *   backup.s3_region     — регион, напр. ru-central1 (для AWS — us-east-1)
 *   backup.s3_bucket     — имя бакета
 *   backup.s3_prefix     — префикс ключей внутри бакета (необязательно)
 *   backup.s3_access_key — идентификатор ключа доступа
 *   backup.s3_secret_key — секретный ключ
 */
final class S3Storage
{
    public const KEEP_DEFAULT = 7;

    public static function configured(): bool
    {
        try {
            if (!Settings::flag('backup.s3_enabled')) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }

        return self::requiredSettings();
    }

    /** Все обязательные настройки заполнены? */
    public static function requiredSettings(): bool
    {
        try {
            return trim((string) Settings::get('backup.s3_endpoint', '')) !== ''
                && trim((string) Settings::get('backup.s3_region', '')) !== ''
                && trim((string) Settings::get('backup.s3_bucket', '')) !== ''
                && trim((string) Settings::get('backup.s3_access_key', '')) !== ''
                && trim((string) Settings::get('backup.s3_secret_key', '')) !== '';
        } catch (Throwable) {
            return false;
        }
    }

    /** Клиент для текущих настроек или null, если хранилище не настроено. */
    public static function client(): ?S3Client
    {
        if (!self::configured()) {
            return null;
        }

        return new S3Client(
            (string) Settings::get('backup.s3_endpoint', ''),
            (string) Settings::get('backup.s3_region', ''),
            (string) Settings::get('backup.s3_bucket', ''),
            (string) Settings::get('backup.s3_access_key', ''),
            (string) Settings::get('backup.s3_secret_key', ''),
            (string) Settings::get('backup.s3_prefix', ''),
        );
    }

    /**
     * Загрузить локальный архив в хранилище и применить ротацию.
     *
     * @return array{ok:bool,uploaded:?string,removed:int,error?:string}
     */
    public function store(string $localFile): array
    {
        $client = self::client();
        if ($client === null) {
            return ['ok' => false, 'uploaded' => null, 'removed' => 0, 'error' => 'Внешнее хранилище не настроено.'];
        }

        if (!is_file($localFile)) {
            return ['ok' => false, 'uploaded' => null, 'removed' => 0, 'error' => 'Локальный архив не найден: ' . $localFile];
        }

        // Название в хранилище совпадает с именем локального файла.
        $name = basename($localFile);
        $uploaded = $client->key($name);

        try {
            $client->put($name, $localFile);
        } catch (Throwable $e) {
            return ['ok' => false, 'uploaded' => null, 'removed' => 0, 'error' => 'Загрузка в S3 не удалась: ' . $e->getMessage()];
        }

        // Ротация в хранилище ведётся отдельно от локальной.
        try {
            $removed = $this->prune($client, (int) Settings::number('backup.s3_keep', 1, 365));
        } catch (Throwable $e) {
            return [
                'ok' => true,
                'uploaded' => $uploaded,
                'removed' => 0,
                'error' => 'Архив загружен, но ротация не удалась: ' . $e->getMessage(),
            ];
        }

        return ['ok' => true, 'uploaded' => $uploaded, 'removed' => $removed];
    }

    /** Проверить доступность хранилища (GET-список).
     * @return array{ok:bool, error?:string}
     */
    public function ping(): array
    {
        $client = self::client();
        if ($client === null) {
            return ['ok' => false, 'error' => 'Внешнее хранилище не настроено.'];
        }

        try {
            $client->ping();

            return ['ok' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Удалить старые копии в хранилище сверх лимита.
     *
     * @return int число удалённых объектов
     */
    private function prune(S3Client $client, int $keep): int
    {
        $objects = $client->list();
        uasort($objects, static fn (array $a, array $b): int => $b['lastModified'] <=> $a['lastModified']);

        $removed = 0;
        foreach (array_slice(array_values($objects), max(0, $keep - 1)) as $object) {
            $name = basename($object['key']);
            $client->delete($name);
            $removed++;
        }

        return $removed;
    }
}
