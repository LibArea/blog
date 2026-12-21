<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\Backup\RestoreService;
use Hleb\Base\Task;

/**
 * Восстановление сайта из резервной копии.
 *
 *   php console restore backup-20261211-033000.tar.gz
 *   php console restore backup-20261211-033000.tar.gz 1   # вернуть и .env
 *   php console restore backup-20261211-033000.tar.gz 0 0 # без .env и без uploads
 *
 * Перед восстановлением автоматически создаётся страховочная копия текущего
 * состояния; при ошибке дампа она применяется обратно. Текущий .env по
 * умолчанию НЕ перезаписывается: на другом хостинге он сломает подключение
 * к базе. Файлы uploads восстанавливаются поверх существующих.
 * Отметка установки (installed.lock) восстанавливается из архива всегда,
 * если она там есть.
 */
class Restore extends Task
{
    /** php console restore [file] [env] [uploads] **/

    protected function run(string $file = '', int $env = 0, int $uploads = 1): int
    {
        if ($file === '') {
            echo 'Укажите архив: php console restore backup-YYYYmmdd-HHMMSS.tar.gz' . PHP_EOL;
            echo 'Доступные копии: ' . PHP_EOL;

            foreach ($this->archives() as $archive) {
                echo '  - ' . $archive . PHP_EOL;
            }

            return self::ERROR_CODE;
        }

        $service = new RestoreService(dirname(__DIR__, 2));
        $result = $service->restore($file, $env !== 0, $uploads !== 0);

        if (!$result['ok']) {
            echo 'Ошибка: ' . $result['error'] . PHP_EOL;

            return self::ERROR_CODE;
        }

        echo 'Восстановлено из ' . $result['file'] . PHP_EOL;
        echo 'Запросов к базе: ' . $result['statements'] . PHP_EOL;
        echo 'Файлов uploads: ' . $result['uploads'] . PHP_EOL;
        echo 'Страховочная копия: ' . $result['safety'] . PHP_EOL;
        echo 'Кэш очищен.' . PHP_EOL;

        return self::SUCCESS_CODE;
    }

    /** @return list<string> */
    private function archives(): array
    {
        $names = [];
        foreach (glob(dirname(__DIR__, 2) . '/storage/backups/backup-*.tar.gz') ?: [] as $path) {
            $names[] = basename($path);
        }
        sort($names);

        return $names;
    }
}
