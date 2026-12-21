<?php

declare(strict_types=1);

/**
 * PDOStatement-заглушка для юнит-тестов.
 *
 * Производный от PDOStatement: реальной базы нет, но fetch()/fetchAll()/
 * fetchColumn() работают по переданным строкам (обычные ассоциативные массивы).
 * Параллельно запоминает SQL и параметры для проверок в тесте.
 */
final class FakeStatement extends PDOStatement
{
    /**
     * @param list<array<string, mixed>> $rows заданные строки для fetchAll
     * @param list<array{string, list<mixed>}> $log куда пишутся выполненные запросы
     */
    public function __construct(private array $rows = [], private ?array &$log = null)
    {
    }

    /** @return array<string, mixed>|false */
    public function fetch(
        $mode = null,
        $cursorOrientation = null,
        $cursorOffset = null
    ): mixed {
        $row = reset($this->rows);

        return $row === false ? false : $row;
    }

    /** @return list<array<string, mixed>> */
    public function fetchAll($mode = null, ...$rest): array
    {
        return $this->rows;
    }

    /** @return mixed */
    public function fetchColumn($column = 0): mixed
    {
        $row = reset($this->rows);
        if ($row === false) {
            return false;
        }
        if (array_key_exists((string) $column, $row)) {
            return $row[$column];
        }

        return reset($row);
    }

    public function rowCount(): int
    {
        return count($this->rows);
    }
}
