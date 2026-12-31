<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\Backup\BackupService;
use App\Services\Backup\S3Storage;
use Hleb\Base\Task;

/**
 * Резервная копия сайта одной командой.
 *
 * В архив попадают: дамп базы (средствами PDO, без mysqldump), отметка
 * установки (installed.lock) и все загруженные файлы. С with-env=1 — ещё .env.
 * Архив кладётся в storage/backups, старые копии сверх лимита удаляются.
 *
 *   php console backup [keep] [with-env]
 *
 * with-env=1 включает .env (только для переноса на другой сервер);
 * installed.lock входит в архив всегда.
 *
 * Восстановление:
 *   php console restore backup-...tar.gz
 */
class Backup extends Task
{
    /** php console backup [keep] **/

    protected function run(int $keep = 7, int $withEnv = 0): int
    {
        $service = new BackupService(dirname(__DIR__, 2));
        $result = $service->create($keep, $withEnv !== 0);

        if (!$result['ok']) {
            echo $result['error'] . PHP_EOL;

            return self::ERROR_CODE;
        }

        echo 'Готово: ' . $result['path'] . PHP_EOL;
        echo 'Размер: ' . BackupService::humanSize((int) $result['size']) . PHP_EOL;
        echo 'Таблиц: ' . $result['tables'] . ', строк: ' . $result['rows'] . ', файлов: ' . $result['files'] . PHP_EOL;
        if ((int) $result['removed'] > 0) {
            echo 'Удалено старых копий: ' . $result['removed'] . PHP_EOL;
        }
        if (!empty($result['s3_uploaded'])) {
            echo 'Внешнее хранилище (S3): ' . $result['s3_uploaded'] . PHP_EOL;
            if ((int) $result['s3_removed'] > 0) {
                echo '  удалено в S3: ' . $result['s3_removed'] . PHP_EOL;
            }
            if (!empty($result['s3_error'])) {
                echo 'S3: ' . $result['s3_error'] . PHP_EOL;
            }
        } elseif (!empty($result['s3_error'])) {
            echo 'S3: ' . $result['s3_error'] . PHP_EOL;
        } elseif (\App\Bootstrap\ContainerFactory::getSingleton(S3Storage::class) instanceof S3Storage && \App\Bootstrap\ContainerFactory::getSingleton(S3Storage::class)->configured()) {
            echo 'Внешнее хранилище (S3): не загружено' . PHP_EOL;
        }
        echo 'Восстановление: php console restore ' . basename($result['path']) . PHP_EOL;

        return self::SUCCESS_CODE;
    }
}
