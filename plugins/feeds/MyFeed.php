<?php

declare(strict_types=1);

namespace Plugins\Feeds;

use App\Services\Auth\AuthService;
use App\Services\Feed\FeedProvider;
use App\Services\Feed\FeedQuery;
use App\Services\Feed\FeedVisibility;
use App\Services\Feed\ViewerAwareFeed;

/**
 * Лента «Моя лента»: записи авторов, на которых подписан текущий читатель.
 *
 * Включена через `?sort=my` на главной. Данные подписок хранятся в
 * ядровой таблице `subscriptions` (target_type = author). Для гостя и для
 * пользователя без подписок возвращается пустая лента — показывать
 * «свежее» мы сознательно не хотим, чтобы «Моя лента» честно отражала
 * именно подписки.
 */
final class MyFeed implements FeedProvider, ViewerAwareFeed
{
    public function __construct(
        private readonly FeedVisibility $feedVisibility,
        private readonly FeedQuery $feedQuery,
    ) {
    }

    public const ID = 'my';

    public function id(): string
    {
        return self::ID;
    }

    /** Персональная лента доступна только вошедшему читателю. */
    public function isAvailableFor(?array $viewer): bool
    {
        return $viewer !== null && (int) ($viewer['id'] ?? 0) > 0;
    }

    public function label(): string
    {
        return 'plugin.feeds.feed_my_label';
    }

    public function priority(): int
    {
        return 5;
    }

    public function page(int $limit, int $offset): array
    {
        $userId = AuthService::currentId();
        if ($userId === null || $userId < 1) {
            return [[], 0];
        }

        $condition = $this->feedVisibility->condition($this->feedVisibility->viewer(), FeedVisibility::SCOPE_FEED);

        return $this->feedQuery->page(
            $condition,
            $limit,
            $offset,
            "INNER JOIN `subscriptions` s
                     ON s.`target_type` = 'author'
                    AND s.`target_id` = p.`author_id`
                    AND s.`user_id` = ?",
            [$userId],
            'p.`published_at` DESC, p.`id` DESC'
        );
    }
}
