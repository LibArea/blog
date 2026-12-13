<?php

declare(strict_types=1);

namespace App\Services\Pagination;

/**
 * Разбор строк страницы с `COUNT(*) OVER () AS total`.
 *
 * Счётчик приходит в каждой строке одного запроса, поэтому список и total
 * не могут разойтись. Служебную колонку `total` в шаблоны и API не отдаём.
 */
final class PageRows
{
    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public static function split(array $rows): array
    {
        $total = 0;
        $items = [];

        foreach ($rows as $row) {
            if ($total === 0) {
                $total = (int) ($row['total'] ?? 0);
            }
            unset($row['total']);
            $items[] = $row;
        }

        return [$items, $total];
    }
}
