<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\MigrationRunner as MigrationRunnerContract;
use Phphleb\Migration\Src\Migration;

/**
 * Адаптер phphleb/migration → App\Contracts\MigrationRunner.
 *
 * Миграции по-прежнему выполняет пакет phphleb/migration (движок Hleb),
 * а приложение зависит только от контракта.
 */
final class HlebMigrationAdapter implements MigrationRunnerContract
{
    public function run(\PDO $pdo, string $directory, string $table = 'migrations'): array
    {
        // phphleb/migration печатает служебные строки в stdout; в веб-запросе
        // это ломает заголовки и редирект (например, при активации плагина).
        $level = ob_get_level();
        ob_start();
        try {
            $migration = new Migration($pdo, $table, $directory);

            return $migration->run();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}
