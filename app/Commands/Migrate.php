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

        $pending = self::pendingCoreLabels($root, $this->connection());
        $pluginPending = self::pendingPluginLabels($root, $this->connection());

        if (($pending !== [] || $pluginPending !== []) && $backup !== 0) {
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

    /**
     * Метки неприменённых миграций ядра: файлы `db/migrations` против таблицы
     * `migrations`. Если БД или таблицы ещё нет, считаем неприменёнными все файлы.
     *
     * @return list<string>
     */
    public static function pendingCoreLabels(string $root, ?\PDO $pdo = null): array
    {
        $applied = [];

        if ($pdo !== null) {
            try {
                $statement = $pdo->query('SELECT `label` FROM `migrations`');
                if ($statement !== false) {
                    $rows = $statement->fetchAll(\PDO::FETCH_COLUMN);
                    $applied = array_map(static fn ($label): string => (string) $label, (array) $rows);
                }
            } catch (\Throwable) {
                // Таблицы миграций ещё нет — считаем, что не применено ничего.
            }
        }

        return self::pendingLabels(rtrim($root, '/\\') . '/db/migrations', $applied);
    }

    /**
     * Метки неприменённых миграций плагинов (учитываются так же, как ядро,
     * чтобы страховочная копия создавалась и при миграции только плагина).
     *
     * @return list<string>
     */
    public static function pendingPluginLabels(string $root, ?\PDO $pdo = null): array
    {
        $pending = [];

        foreach (glob(rtrim($root, '/\\') . '/plugins/*/migrations', GLOB_ONLYDIR) ?: [] as $dir) {
            $slug = basename(dirname($dir));
            if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $slug)) {
                continue;
            }
            if (!\App\Services\Plugins\PluginManager::isDirectoryCompatible(dirname($dir))
                || \App\Services\Plugins\PluginMigrator::collision($slug, $root) !== null
            ) {
                continue;
            }

            $table = \App\Services\Plugins\PluginMigrator::migrationTable($slug);
            $applied = self::appliedPluginLabels($pdo, $table);
            foreach (self::pendingLabels($dir, $applied) as $label) {
                $pending[] = $slug . ':' . $label;
            }
        }

        sort($pending);

        return $pending;
    }

    /**
     * @return list<string>
     */
    private static function appliedPluginLabels(?\PDO $pdo, string $table): array
    {
        if ($pdo === null) {
            return [];
        }

        try {
            $statement = $pdo->query('SELECT `label` FROM `' . $table . '`');
            if ($statement === false) {
                return [];
            }

            $rows = $statement->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\Throwable) {
            // Таблицы миграций плагина ещё нет — считаем, что не применено ничего.
            return [];
        }

        return array_map(static fn ($label): string => (string) $label, (array) $rows);
    }

    private function connection(): ?\PDO
    {
        try {
            return BackupService::connection();
        } catch (\Throwable) {
            return null;
        }
    }

}
