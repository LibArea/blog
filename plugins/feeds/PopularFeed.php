<?php

declare(strict_types=1);

namespace Plugins\Feeds;

use App\Services\Feed\FeedProvider;
use App\Services\Feed\FeedQuery;
use App\Services\Feed\FeedVisibility;

/**
 * Лента «Популярное»: опубликованные записи по просмотрам, реакциям и свежести.
 *
 * Включена через `?sort=popular` на главной. Просмотры ядро копит в
 * `posts.views` (см. docs/architecture.md: Services\Analytics\EntryViews),
 * реакции — в `reactions` (`target_type = 'entry'`, старый `post` поддерживается). Итоговый вес:
 * `(просмотры + реакции × 5) / (часы с публикации + 2) ^ 0.8`, поэтому старые
 * популярные записи постепенно уступают свежим.
 */
final class PopularFeed implements FeedProvider
{
    public function __construct(
        private readonly FeedVisibility $feedVisibility,
        private readonly FeedQuery $feedQuery,
    ) {
    }

    public const ID = 'popular';

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'plugin.feeds.feed_popular_label';
    }

    public function priority(): int
    {
        return 15;
    }

    public function page(int $limit, int $offset): array
    {
        $condition = $this->feedVisibility->condition($this->feedVisibility->viewer(), FeedVisibility::SCOPE_FEED);

        return $this->feedQuery->page(
            $condition,
            $limit,
            $offset,
            'LEFT JOIN (
                SELECT `target_id`, COUNT(*) AS `cnt`
                FROM `reactions`
                WHERE `target_type` IN (\'entry\', \'post\')
                GROUP BY `target_id`
             ) r ON r.`target_id` = p.`id`',
            [],
            '((p.`views` + COALESCE(r.`cnt`, 0) * 5) / POW(GREATEST(TIMESTAMPDIFF(HOUR, p.`published_at`, NOW()), 0) + 2, 0.8)) DESC, p.`published_at` DESC, p.`id` DESC'
        );
    }
}
