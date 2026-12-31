<?php

declare(strict_types=1);

namespace App\Services\Feed;

use App\Models\EntryQuery;

/**
 * Встроенная лента главной: опубликованные записи по дате публикации.
 */
final class LatestFeed implements FeedProvider
{
    public function __construct(
        private readonly EntryQuery $entryQuery,
        private readonly FeedVisibility $feedVisibility,
    ) {
    }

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
        $condition = $this->feedVisibility->condition($this->feedVisibility->viewer(), FeedVisibility::SCOPE_FEED);

        return $this->entryQuery->visibleFeedPage($condition, $limit, $offset);
    }

    public function priority(): int
    {
        return 10;
    }
}
