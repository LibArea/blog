<?php

declare(strict_types=1);

namespace App\Services\Feed;

use App\Models\PostQuery;

/**
 * Встроенная лента главной: опубликованные записи по дате публикации.
 */
final class LatestFeed implements FeedProvider
{
    public function id(): string
    {
        return FeedRegistry::DEFAULT;
    }

    public function label(): string
    {
        return 'feed.latest';
    }

    public function page(int $limit, int $offset): array
    {
        $condition = FeedVisibility::condition(FeedVisibility::viewer(), FeedVisibility::SCOPE_FEED);

        return PostQuery::visibleFeedPage($condition, $limit, $offset);
    }

    public function priority(): int
    {
        return 10;
    }
}
