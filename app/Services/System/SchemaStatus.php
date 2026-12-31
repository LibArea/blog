<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Services\Installer;
use Throwable;

/**
 * Состояние схемы БД относительно файлов миграций HLEB (phphleb/migration).
 *
 * Пакет хранит применённые миграции в таблице `migrations` (label, datecreate).
 * Таблица `phinxlog` — наследство старой установки, здесь не используется.
 *
 * Сервис только сравнивает и запускает: сами миграции лежат в `db/migrations`,
 * выполнение идёт через `Installer::migrate()` — без консоли, как на обычном
 * хостинге.
 */
final class SchemaStatus
{
    public const TABLE = 'migrations';

    public function __construct(private readonly string $root)
    {
    }

    /**
     * Миграции из папки: версия, имя класса, имя файла.
     *
     * @return array<int, array{version:int,name:string,file:string}>
     */
    public static function scan(string $dir): array
    {
        $result = [];

        foreach (glob(rtrim($dir, '/\\') . '/Migration_*.php') ?: [] as $file) {
            $class = basename($file, '.php');
            $parts = explode('_', $class);

            if (count($parts) < 3 || $parts[0] !== 'Migration' || !ctype_digit($parts[1] ?? '')) {
                continue;
            }

            $result[] = [
                'version' => (int) $parts[1],
                'name' => implode('_', array_slice($parts, 2)),
                'file' => basename($file),
            ];
        }

        usort($result, static fn (array $a, array $b): int => $a['version'] <=> $b['version']);

        return $result;
    }

    /**
     * Неприменённые миграции: есть файл, нет записи в таблице.
     *
     * @param array<int, array{version:int,name:string,file:string}> $files
     * @param array<int, int> $applied
     * @return array<int, array{version:int,name:string,file:string}>
     */
    public static function compare(array $files, array $applied): array
    {
        $done = array_flip(array_map('intval', $applied));

        return array_values(array_filter(
            $files,
            static fn (array $file): bool => !isset($done[$file['version']])
        ));
    }

    /**
     * @return array{
     *   ok:bool,
     *   error:?string,
     *   pending:array<int, array{version:int,name:string,file:string}>,
     *   applied:int,
     *   total:int,
     *   table:bool
     * }
     */
    public function pending(): array
    {
        $files = self::scan($this->root . '/db/migrations');
        $applied = [];
        $table = true;
        $error = null;

        $pending = [];
        $pluginAppliedCount = 0;
        $pluginTotal = 0;
        try {
            $pdo = (new Installer($this->root))->pdo();
            $statement = $pdo->query('SELECT `label` FROM `' . self::TABLE . '`');
            $rows = $statement !== false ? $statement->fetchAll(\PDO::FETCH_COLUMN) : [];
            $applied = array_map('intval', $rows);
            $pending = self::compare($files, $applied);
            [$pluginPending, $pluginAppliedCount, $pluginTotal] = $this->pluginPending($pdo);
            $pending = array_merge($pending, $pluginPending);
        } catch (Throwable $e) {
            $table = false;
            $error = $e->getMessage();
        }

        return [
            'ok' => $error === null,
            'error' => $error,
            'pending' => $pending,
            'applied' => count($applied) + $pluginAppliedCount,
            'total' => count($files) + $pluginTotal,
            'table' => $table,
        ];
    }

    /**
     * Неприменённые миграции плагинов — тем же расчётом, что CLI и мигратор.
     *
     * @return array{0: array<int, array{version:int,name:string,file:string}>, 1:int, 2:int}
     */
    private function pluginPending(\PDO $pdo): array
    {
        $pending = [];
        $appliedCount = 0;
        $total = 0;

        foreach (glob($this->root . '/plugins/*/migrations', GLOB_ONLYDIR) ?: [] as $dir) {
            $slug = basename(dirname($dir));
            if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $slug)) {
                continue;
            }
            if (!\App\Services\Plugins\PluginManager::isDirectoryCompatible(dirname($dir))
                || \App\Services\Plugins\PluginMigrator::collision($slug, $this->root) !== null
            ) {
                continue;
            }

            $files = self::scan($dir);
            if ($files === []) {
                continue;
            }
            $table = \App\Services\Plugins\PluginMigrator::migrationTable($slug);
            $applied = [];
            try {
                $statement = $pdo->query('SELECT `label` FROM `' . $table . '`');
                if ($statement !== false) {
                    $applied = array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
                }
            } catch (Throwable) {
                // Таблицы журнала ещё нет: все файлы плагина ожидают применения.
            }

            $appliedCount += count($applied);
            $total += count($files);
            foreach (self::compare($files, $applied) as $item) {
                $item['name'] = $slug . ': ' . $item['name'];
                $item['file'] = $slug . '/' . $item['file'];
                $pending[] = $item;
            }
        }

        return [$pending, $appliedCount, $total];
    }

    /**
     * Применить все доступные миграции.
     *
     * @return array{ok:bool,output:string,pending:array<int, array{version:int,name:string,file:string}>}
     */
    public function migrate(): array
    {
        $result = (new Installer($this->root))->migrate();
        $state = $this->pending();

        return [
            'ok' => $result['ok'],
            'output' => $result['output'],
            'pending' => $state['pending'],
        ];
    }
}
