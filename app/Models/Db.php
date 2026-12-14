<?php

declare(strict_types=1);

namespace App\Models;

use Hleb\Static\DB as HlebDb;
use PDOStatement;

/**
 * Обёртка над HLEB DB с гарантированным PDOStatement.
 *
 * DB::run() объявлен как PDOStatement|false: при ошибке запроса код падал
 * на вызове метода у false. Здесь ошибка превращается в исключение с
 * запросом в сообщении, а статический анализ видит нормальный тип.
 */
final class Db
{
    /**
     * Выполнить запрос и вернуть statement.
     *
     * @param array<int|string, mixed> $params
     */
    public static function run(string $sql, array $params = []): PDOStatement
    {
        $statement = HlebDb::run($sql, $params);

        if ($statement === false) {
            throw new \RuntimeException('Запрос не выполнен: ' . mb_substr($sql, 0, 200));
        }

        return $statement;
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
