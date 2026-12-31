<?php

declare(strict_types=1);

namespace App\Contracts;

use PDOStatement;

/**
 * Абстракция над базой данных — единственная точка, через которую бизнес-логика
 * касается persistence. Hleb2-адаптер (App\Models\Db) реализует этот интерфейс;
 * тесты могут подставлять MockDatabase, реплика — ReadOnlyDatabase, прокси —
 * CachingDatabase. Модели не знают, кто именно выполняет запрос.
 */
interface Database
{
    /**
     * Выполнить запрос и вернуть statement.
     *
     * @param array<int|string, mixed> $params
     */
    public function run(string $sql, array $params = []): PDOStatement;

    /**
     * id последней вставленной записи (lastInsertId).
     */
    public function lastId(): int;

    /**
     * Экранировать строковый литерал для SQL-фрагмента (PDO::quote).
     */
    public function quote(string $value): string;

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
    public function transaction(callable $callback): mixed;

    /**
     * Существует ли таблица в базе (проверка метаданных схемы).
     */
    public function hasTable(string $table): bool;
}
