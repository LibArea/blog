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
     * @param array<int, array<string, mixed>> $posts
     * @param array<string, mixed>|null $viewer
     */
    private function protectListing(array $posts, ?array $viewer): void
    {
        if ($viewer === null) {
            return;
        }

        PageCache::disable();
        $this->response()->setHeader('Cache-Control', 'private, no-store');

        if (FeedVisibility::hasRestricted($posts)) {
            $this->response()->setHeader('X-Robots-Tag', 'noindex, nofollow');
        }
    }

    /**
     * Оставить только публичные записи — для структурированных данных SEO.
     *
     * @param array<int, array<string, mixed>> $posts
     * @return array<int, array<string, mixed>>
     */
    private function publicPosts(array $posts): array
    {
        return array_values(array_filter(
            $posts,
            static fn (array $post): bool => (string) ($post['visibility'] ?? EntryAccess::PUBLIC) === EntryAccess::PUBLIC
        ));
    }
}
