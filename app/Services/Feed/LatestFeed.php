<?php

declare(strict_types=1);

namespace App\Services\Feed;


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

        return \App\Bootstrap\BaseContainer::instance()->postQuery()->visibleFeedPage($condition, $limit, $offset);
    }

    public function priority(): int
    {
        return 10;
    }
}
