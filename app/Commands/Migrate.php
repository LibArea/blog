<?php

declare(strict_types=1);

namespace App\Commands;

use Hleb\Base\Task;

/**
 * Применить миграции базы вручную.
 *
 *   php console migrate
 *
 * Обычно миграции запускает мастер установки и обслуживание,
 * команда нужна для разработки и после обновления файлов.
 */
class Migrate extends Task
{
    /** php console migrate **/

    protected function run(): int
    {
        $result = (new \Installer(dirname(__DIR__, 2)))->migrate();

        echo $result['output'], PHP_EOL;

        return $result['ok'] ? self::SUCCESS_CODE : self::ERROR_CODE;
    }
}
