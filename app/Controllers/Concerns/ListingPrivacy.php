<?php

declare(strict_types=1);

namespace App\Controllers\Concerns;

use App\Services\Cache\PageCache;
use App\Services\Content\EntryAccess;
use App\Services\Feed\FeedVisibility;

/**
 * Заголовки для списков, зависящих от зрителя.
 */
trait ListingPrivacy
{
    /**
     * Авторизованный зритель видит в ленте свои непубличные записи, поэтому
     * такой ответ нельзя кэшировать и индексировать.
     *
     * @param array<int, array<string, mixed>> $entries
     * @param array<string, mixed>|null $viewer
     */
    private function protectListing(array $entries, ?array $viewer): void
    {
        if ($viewer === null) {
            return;
        }

        PageCache::disable();
        $this->response()->setHeader('Cache-Control', 'private, no-store');

        if (FeedVisibility::hasRestricted($entries)) {
            $this->response()->setHeader('X-Robots-Tag', 'noindex, nofollow');
        }
    }

    /**
     * Оставить только публичные записи — для структурированных данных SEO.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array<int, array<string, mixed>>
     */
    private function publicPosts(array $entries): array
    {
        return array_values(array_filter(
            $entries,
            static fn (array $entry): bool => (string) ($entry['visibility'] ?? EntryAccess::PUBLIC) === EntryAccess::PUBLIC
        ));
    }
}
