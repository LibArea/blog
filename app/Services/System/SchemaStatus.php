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

        try {
            $pdo = (new Installer($this->root))->pdo();
            $statement = $pdo->query('SELECT `label` FROM `' . self::TABLE . '`');
            $rows = $statement !== false ? $statement->fetchAll(\PDO::FETCH_COLUMN) : [];
            $applied = array_map('intval', $rows);
        } catch (Throwable $e) {
            $table = false;
            $error = $e->getMessage();
        }

        return [
            'ok' => $error === null,
            'error' => $error,
            'pending' => self::compare($files, $applied),
            'applied' => count($applied),
            'total' => count($files),
            'table' => $table,
        ];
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
