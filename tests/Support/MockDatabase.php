<?php

declare(strict_types=1);

use App\Contracts\Database;

/**
 * In-memory заглушка базы данных для юнит-тестов моделей.
 *
 * Модели ходят через фасад App\Models\Db; тест подставляет этот адаптер вызовом
 * Db::setAdapter($mock). На запросы возвращаются строки по правилу сопоставления,
 * а выполненные SQL/параметры пишутся в лог для assert-проверок.
 *
 * Правила сопоставления (по очереди):
 *  - если задан $bySqlPrefix[prefix] — и SQL начинается с этого префикса, вернуть эти строки;
 *  - иначе — снять следующий результат из $sequence (очередь вызовов);
 *  - если ничего не задано — вернуть пустой statement (0 строк).
 */
final class MockDatabase implements Database
{
    /** @var list<array{string, list<mixed>}> лог выполненных запросов */
    private array $log = [];

    private int $sequenceIndex = 0;

    /**
     * @param array<string, list<array<string, mixed>>> $bySqlPrefix результат по префиксу SQL
     * @param list<list<array<string, mixed>>> $sequence результаты по порядку вызовов
     */
    public function __construct(
        private array $bySqlPrefix = [],
        private array $sequence = [],
    ) {
    }

    /** Цепочка: результат для запросов с указанным префиксом (с учётом регистра). */
    public function rowsForPrefix(string $prefix, array $rows): self
    {
        $this->bySqlPrefix[$prefix] = $rows;

        return $this;
    }

    /** Цепочка: результат для следующего по порядку запроса. */
    public function rowsForNext(array $rows): self
    {
        $this->sequence[] = $rows;

        return $this;
    }

    /** Выполненные запросы: list<array{string, list<mixed>}>. */
    public function queries(): array
    {
        return $this->log;
    }

    /** true, если был выполнен запрос, начинающийся с $prefix. */
    public function executedPrefix(string $prefix): bool
    {
        foreach ($this->log as [$sql]) {
            if (str_starts_with($sql, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public function run(string $sql, array $params = []): PDOStatement
    {
        $this->log[] = [$sql, $params];

        $rows = null;
        foreach ($this->bySqlPrefix as $prefix => $forPrefix) {
            if (str_starts_with($sql, $prefix)) {
                $rows = $forPrefix;
                break;
            }
        }
        if ($rows === null && $this->sequence !== []) {
            $rows = $this->sequence[$this->sequenceIndex] ?? [];
            $this->sequenceIndex++;
        }
        if ($rows === null) {
            $rows = [];
        }

        return new FakeStatement($rows);
    }

    public function lastId(): int
    {
        $last = $this->log !== [] ? $this->log[count($this->log) - 1][0] : '';

        return (int) preg_match('/INSERT/i', $last) ? 1 : 0;
    }

    public function transaction(callable $callback): mixed
    {
        // Имитация транзакции: просто выполняем callback (вложенность не нужна).
        return $callback();
    }

    public function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    public function hasTable(string $table): bool
    {
        return true;
    }
}
