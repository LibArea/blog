<?php

declare(strict_types=1);

namespace App\Services\Backup;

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
            if (!\App\Repositories\SettingsLocator::get()->flag('backup.s3_enabled')) {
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
            return trim((string) \App\Repositories\SettingsLocator::get()->get('backup.s3_endpoint', '')) !== ''
                && trim((string) \App\Repositories\SettingsLocator::get()->get('backup.s3_region', '')) !== ''
                && trim((string) \App\Repositories\SettingsLocator::get()->get('backup.s3_bucket', '')) !== ''
                && trim((string) \App\Repositories\SettingsLocator::get()->get('backup.s3_access_key', '')) !== ''
                && trim((string) \App\Repositories\SettingsLocator::get()->get('backup.s3_secret_key', '')) !== '';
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
            (string) \App\Repositories\SettingsLocator::get()->get('backup.s3_endpoint', ''),
            (string) \App\Repositories\SettingsLocator::get()->get('backup.s3_region', ''),
            (string) \App\Repositories\SettingsLocator::get()->get('backup.s3_bucket', ''),
            (string) \App\Repositories\SettingsLocator::get()->get('backup.s3_access_key', ''),
            (string) \App\Repositories\SettingsLocator::get()->get('backup.s3_secret_key', ''),
            (string) \App\Repositories\SettingsLocator::get()->get('backup.s3_prefix', ''),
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

        // Ротация в хранилище ведётся отдельно от локальной. Свежий объект
        // исключаем из кандидатов на удаление и оставляем до keep − 1 старых.
        try {
            $removed = $this->prune($client, (int) \App\Repositories\SettingsLocator::get()->number('backup.s3_keep', 1, 365), $uploaded);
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
    private function prune(S3Client $client, int $keep, string $currentKey): int
    {
        $removed = 0;
        foreach (self::excessKeys($client->list(), $currentKey, $keep) as $key) {
            if ($key === $currentKey) {
                continue;
            }
            $client->deleteKey($key);
            $removed++;
        }

        return $removed;
    }

    /**
     * Ключи старых копий, которые нужно удалить в S3.
     *
     * Свежий ключ $currentKey не попадает в кандидаты: он уже занимает одно
     * место из $keep, поэтому удаляются только более старые копии сверх keep − 1.
     * При одинаковом lastModified порядок задаёт номер копии и полный ключ.
     *
     * @param array<int, array{key:string,lastModified:int,size:int}> $objects
     * @return list<string>
     */
    public static function excessKeys(array $objects, string $currentKey, int $keep): array
    {
        $keep = max(1, $keep);
        $currentDir = dirname($currentKey);
        $previous = [];
        foreach ($objects as $object) {
            $key = (string) $object['key'];
            if ($key === $currentKey || dirname($key) !== $currentDir) {
                continue;
            }
            $name = basename($key);
            if (!str_starts_with($name, 'backup-') || !str_ends_with($name, '.tar.gz')) {
                continue;
            }
            $previous[] = $object;
        }

        $suffix = static function (string $key): int {
            return preg_match('/^backup-\d{8}-\d{6}-(\d+)\.tar\.gz$/', basename($key), $m) === 1
                ? (int) $m[1]
                : 1;
        };

        usort($previous, static function (array $a, array $b) use ($suffix): int {
            $byTime = $b['lastModified'] <=> $a['lastModified'];
            if ($byTime !== 0) {
                return $byTime;
            }
            $bySuffix = $suffix($b['key']) <=> $suffix($a['key']);
            if ($bySuffix !== 0) {
                return $bySuffix;
            }

            return strcmp($b['key'], $a['key']);
        });

        return array_values(array_map(
            static fn (array $object): string => (string) $object['key'],
            array_slice($previous, max(0, $keep - 1))
        ));
    }
}
