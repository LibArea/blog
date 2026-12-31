<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\Health\Readiness;
use Hleb\Base\Task;

/**
 * Проверка готовности сайта к работе в интернете.
 *
 *   php console doctor
 *
 * Код возврата 1, если есть ошибки — удобно для cron и CI.
 */
class Doctor extends Task
{
    /** php console doctor **/

    protected function run(): int
    {
        $checks = $this->container->readinessService()->checks();

        $errors = 0;
        $warnings = 0;

        foreach ($checks as $check) {
            if ($check['ok']) {
                $mark = ' OK ';
            } elseif ($check['severity'] === 'error') {
                $mark = 'FAIL';
                $errors++;
            } else {
                $mark = 'WARN';
                $warnings++;
            }

            $line = sprintf('[%s] %s', $mark, $check['label']);

            if (!$check['ok'] && $check['hint'] !== '') {
                $line .= ' — ' . $check['hint'];
            }

            echo $line . PHP_EOL;
        }

        echo PHP_EOL;
        echo $errors === 0 ? 'Готово к работе.' : 'Ошибок: ' . $errors . '.';
        if ($warnings > 0) {
            echo ' Предупреждений: ' . $warnings . '.';
        }
        echo PHP_EOL;

        return $errors > 0 ? self::ERROR_CODE : self::SUCCESS_CODE;
    }
}
