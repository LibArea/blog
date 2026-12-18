<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database as DatabaseContract;
use PDOStatement;

/**
 * Статический фасад над App\Models\HlebDatabaseAdapter (Database).
 *
 * Сохраняет прежний API Db::run()/lastId()/transaction()/hasTable(), на который
 * опираются текущие модели и контроллеры. Внутри — синглтон-адаптер, реализующий
 * App\Contracts\Database.
 *
 * Это переходный слой: на Шаге 2 модели получат Database через конструктор,
 * и этот фасад можно будет снять.
 */
final class Db
{
    private static ?DatabaseContract $adapter = null;

    /** Точка подмены для тестов; null сбрасывает к продакшен-адаптеру. Продакшен не вызывает. */
    public static function setAdapter(?DatabaseContract $adapter): void
    {
        self::$adapter = $adapter;
    }

    /** Возвращает адаптер (ленивая инициализация). */
    public static function adapter(): DatabaseContract
    {
        return self::$adapter ??= new HlebDatabaseAdapter();
    }

    /**
     * Выполнить запрос и вернуть statement.
     *
     * @param array<int|string, mixed> $params
     */
    public static function run(string $sql, array $params = []): PDOStatement
    {
        return self::adapter()->run($sql, $params);
    }

    /**
     * Существует ли таблица в базе (проверка метаданных схемы).
     */
    public static function hasTable(string $table): bool
    {
        return self::adapter()->hasTable($table);
    }

    /**
     * id последней вставленной строки (lastInsertId).
     */
    public static function lastId(): int
    {
        return self::adapter()->lastId();
    }

    /**
     * Выполнить callback в транзакции: запросы внутри применяются вместе или
     * откатываются все при исключении.
     *
     * Вложенный вызов присоединяется к внешней транзакции (без savepoint) —
     * откат выполняет внешний вызов.
     *
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public static function transaction(callable $callback): mixed
    {
        return self::adapter()->transaction($callback);
    }
}
