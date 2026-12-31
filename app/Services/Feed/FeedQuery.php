<?php

declare(strict_types=1);

namespace App\Services\Feed;

use App\Models\EntryFeedQuery;

/**
 * Общая выборка страницы пользовательской ленты.
 *
 * Применяет условие видимости (FeedVisibility), фильтр языка контента,
 * пагинацию и считает общее количество записей. Плагин может передать
 * дополнительные JOIN'ы и свой ORDER BY, не дублируя остальную часть SQL.
 */
final class FeedQuery
{
    public function __construct(private readonly EntryFeedQuery $entryFeedQuery)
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
        return $this->entryFeedQuery->page($condition, $limit, $offset, $extraJoins, $extraParams, $orderBy);
    }
}
