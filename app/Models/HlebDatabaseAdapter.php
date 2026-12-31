<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database as DatabaseContract;
use Hleb\Static\DB as HlebDb;
use PDOStatement;

/**
 * Адаптер Hleb2 → App\Contracts\Database.
 *
 * Реализует интерфейс Database instance-методами. Модели на Шаге 2 будут
 * получать Database через конструктор; сайт и текущие модели продолжают
 * ходить через статический фасад App\Models\Db (см. Db::run()), который
 * делегирует этому адаптеру.
 */
final class HlebDatabaseAdapter implements DatabaseContract
{
    /**
     * Выполнить запрос и вернуть statement.
     *
     * @param array<int|string, mixed> $params
     */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $statement = HlebDb::run($sql, $params);

        if ($statement === false) {
            throw new \RuntimeException('Запрос не выполнен: ' . mb_substr($sql, 0, 200));
        }

        return $statement;
    }

    /**
     * Экранировать строковый литерал для SQL-фрагмента (PDO::quote).
     */
    public function quote(string $value): string
    {
        // PdoManager::quote() прокидывает второй аргумент в PDO::quote(),
        // поэтому явно передаём тип PARAM_STR, иначе в PHP 8.2 будет null.
        $quoted = HlebDb::getPdoInstance()->quote($value, \PDO::PARAM_STR);
        if ($quoted === false) {
            throw new \RuntimeException('Не удалось экранировать строку для SQL.');
        }

        return $quoted;
    }

    /**
     * Существует ли таблица в базе (проверка метаданных схемы).
     */
    public function hasTable(string $table): bool
    {
        $statement = HlebDb::run("SHOW TABLES LIKE '" . addcslashes($table, "\\'") . "'");

        if ($statement === false) {
            return false;
        }

        return $statement->fetchColumn() !== false;
    }

    /**
     * id последней вставленной строки (lastInsertId).
     */
    public function lastId(): int
    {
        return (int) HlebDb::getPdoInstance()->lastInsertId();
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
    public function transaction(callable $callback): mixed
    {
        $pdo = HlebDb::getPdoInstance();

        if ($pdo->inTransaction()) {
            return $callback();
        }

        $pdo->beginTransaction();

        try {
            $result = $callback();
            $pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            try {
                $pdo->rollBack();
            } catch (\Throwable) {
                // Транзакция уже завершена внутри callback — откатывать нечего.
            }

            throw $e;
        }
    }
}
