<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\Backup\BackupService;
use Hleb\Base\Task;

/**
 * Применить миграции базы вручную.
 *
 *   php console migrate        # со страховочной копией
 *   php console migrate 0      # без копии
 *
 * Обычно миграции запускает мастер установки и обслуживание; команда нужна
 * для разработки и после обновления файлов.
 *
 * Если есть неприменённые миграции, сначала делается резервная копия: при
 * ошибке в SQL откатывать нечего, DDL в MySQL транзакцией не закрывается.
 * Копия не подчищается лимитом хранения, чтобы не удалить чужие бэкапы.
 */
class Migrate extends Task
{
    /** php console migrate [backup] **/

    protected function run(int $backup = 1): int
    {
        $root = dirname(__DIR__, 2);

        $pending = self::pendingLabels($root . '/db/migrations', $this->appliedLabels());

        if ($pending !== [] && $backup !== 0) {
            $result = (new BackupService($root))->create(9999);

            if (!$result['ok']) {
                echo 'Резервная копия не создана, миграции отменены: ' . $result['error'] . PHP_EOL;

                return self::ERROR_CODE;
            }

            echo 'Резервная копия: ' . basename($result['path']) . PHP_EOL;
        }

        $result = (new \App\Services\Installer($root))->migrate();

        echo $result['output'], PHP_EOL;

        return $result['ok'] ? self::SUCCESS_CODE : self::ERROR_CODE;
    }

    /**
     * Метки миграций, которых ещё нет в таблице `migrations`.
     *
     * @param list<string> $applied
     * @return list<string>
     */
    public static function pendingLabels(string $dir, array $applied): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $pending = [];

        foreach (glob($dir . '/Migration_*.php') ?: [] as $file) {
            if (preg_match('/^Migration_(\d+)_/', basename($file), $m) !== 1) {
                continue;
            }
            if (!in_array($m[1], $applied, true)) {
                $pending[] = $m[1];
            }
        }

        sort($pending);

        return $pending;
    }

    /** @return list<string> */
    private function appliedLabels(): array
    {
        try {
            $statement = BackupService::connection()->query('SELECT `label` FROM `migrations`');
            if ($statement === false) {
                return [];
            }

            $rows = $statement->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\Throwable) {
            // Схемы ещё нет — считаем, что не применено ничего.
            return [];
        }

        return array_map(static fn ($label): string => (string) $label, (array) $rows);
    }
}
