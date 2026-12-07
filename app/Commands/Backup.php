<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\Backup\BackupService;
use Hleb\Base\Task;

/**
 * Резервная копия сайта одной командой.
 *
 * В архив попадают: дамп базы (средствами PDO, без mysqldump), .env,
 * признак установки и все загруженные файлы. Архив кладётся в storage/backups,
 * старые копии сверх лимита удаляются.
 *
 *   php console backup [keep]
 *
 * Восстановление:
 *   mysql -u user -p dbname < db.sql
 *   tar -xzf backup-...tar.gz -C /путь/к/проекту
 */
class Backup extends Task
{
    /** php console backup [keep] **/

    protected function run(int $keep = 7): int
    {
        $service = new BackupService(dirname(__DIR__, 2));
        $result = $service->create($keep);

        if (!$result['ok']) {
            echo ($result['error'] ?? 'Не удалось создать резервную копию.') . PHP_EOL;

            return self::ERROR_CODE;
        }

        echo 'Готово: ' . $result['path'] . PHP_EOL;
        echo 'Размер: ' . BackupService::humanSize((int) $result['size']) . PHP_EOL;
        echo 'Таблиц: ' . $result['tables'] . ', строк: ' . $result['rows'] . ', файлов: ' . $result['files'] . PHP_EOL;
        if ((int) $result['removed'] > 0) {
            echo 'Удалено старых копий: ' . $result['removed'] . PHP_EOL;
        }
        echo 'Восстановление: mysql < db.sql, затем tar -xzf ... -C корень_проекта' . PHP_EOL;

        return self::SUCCESS_CODE;
    }
}
