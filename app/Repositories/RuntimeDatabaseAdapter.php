<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Database;
use App\Models\Db;
use PDOStatement;

/**
 * Адаптер Database, который на каждом вызове берёт текущий адаптер фасада Db.
 *
 * Нужен для DI-контейнера: в тестах Db::setAdapter() подменяет базу уже после
 * создания singleton-сервисов, и репозиторий не должен держать старый объект.
 */
final class RuntimeDatabaseAdapter implements Database
{
    /** @param array<int|string, mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        return Db::adapter()->run($sql, $params);
    }

    public function lastId(): int
    {
        return Db::adapter()->lastId();
    }

    public function quote(string $value): string
    {
        return Db::adapter()->quote($value);
    }

    public function transaction(callable $callback): mixed
    {
        return Db::adapter()->transaction($callback);
    }

    public function hasTable(string $table): bool
    {
        return Db::adapter()->hasTable($table);
    }
}
