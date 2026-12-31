<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\Backup\BackupService;
use App\Services\Maintenance\Maintenance as MaintenanceService;
use Hleb\Base\Task;

/**
 * Ежедневное обслуживание: чистка служебных таблиц, кэша и логов, бэкап.
 *
 *   php console maintenance        # с бэкапом
 *   php console maintenance 0      # только чистка
 *
 * Тот же набор задач доступен без консоли: GET /cron/{token}
 * и автоматический запуск раз в сутки при посещении сайта.
 */
class Maintenance extends Task
{
    /** php console maintenance [backup] **/

    protected function run(int $backup = 1): int
    {
        $service = $this->container->maintenanceService();
        $report = $service->run($backup !== 0, 7);
        $service->touch();

        echo 'Удалено просроченных лимитов: ' . $report['rate_limits'] . PHP_EOL;
        echo 'Удалено записей аудита: ' . $report['audit_logs'] . PHP_EOL;
        echo 'Удалено автосохранений: ' . $report['autosaves'] . PHP_EOL;
        echo 'Удалено страниц из кэша: ' . $report['page_cache'] . PHP_EOL;
        echo 'Удалено старых логов: ' . $report['logs'] . PHP_EOL;
        echo 'Удалено старых сообщений с формы связи: ' . $report['contact_messages'] . PHP_EOL;

        if ($report['backup'] === null) {
            echo 'Бэкап: пропущен' . PHP_EOL;

            return self::SUCCESS_CODE;
        }

        if (!$report['backup']['ok']) {
            echo 'Бэкап не сделан: ' . $report['backup']['error'] . PHP_EOL;

            return self::ERROR_CODE;
        }

        echo 'Бэкап: ' . $report['backup']['path']
            . ' (' . BackupService::humanSize((int) $report['backup']['size']) . ')' . PHP_EOL;

        return self::SUCCESS_CODE;
    }
}
