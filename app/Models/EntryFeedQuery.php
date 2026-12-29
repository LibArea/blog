<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;
use App\Services\Pagination\PageRows;

/**
 * Выборка страницы пользовательской ленты: условие видимости, язык контента,
 * дополнительные JOIN'ы плагина, сортировка и общее количество записей.
 */
final class EntryFeedQuery
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array{sql: string, params: array<int, mixed>} $condition условие FeedVisibility
     * @param string $extraJoins дополнительные JOIN'ы после JOIN'ов автора и обложки
     * @param array<int, mixed> $extraParams параметры для extraJoins (в порядке `?`)
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public function page(
        array $condition,
        int $limit,
        int $offset,
        string $extraJoins = '',
        array $extraParams = [],
        string $orderBy = 'p.`is_pinned` DESC, p.`published_at` DESC, p.`id` DESC'
    ): array {
        $limit = max(1, $limit);
        $offset = max(0, $offset);

        [$localeSql, $localeParams] = EntryQuery::localeCondition();
        $joins = EntrySelect::JOINS_AUTHOR_COVER
            . ($extraJoins !== '' ? "\n" . trim($extraJoins) : '');
        [$typeSql, $typeParams] = \App\Services\Content\EntryTypes::feedSql();
        $where = $typeSql . ' AND ' . $condition['sql'] . $localeSql;
        $params = [...$extraParams, ...$typeParams, ...$condition['params'], ...$localeParams];

        $rows = $this->db->run(
            'SELECT ' . EntrySelect::COLUMNS_AUTHOR_COVER . ",
                    COUNT(*) OVER () AS `total` "
            . $joins . "
             WHERE " . $where . "
             ORDER BY " . $orderBy . "
             LIMIT ? OFFSET ?",
            [...$params, $limit, $offset]
        )->fetchAll();

        [$entries, $total] = PageRows::split((array) $rows);

        if ($entries === [] && $offset > 0) {
            $total = (int) $this->db->run(
                'SELECT COUNT(*) ' . $joins . ' WHERE ' . $where,
                $params
            )->fetchColumn();
        }

        return [$entries, $total];
    }
}
