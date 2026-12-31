<?php

declare(strict_types=1);

namespace Plugins\Karma;

use App\Models\Db;
use App\Models\EntryQuery;
use App\Models\EntrySelect;
use App\Models\PublishedScope;
use App\Services\Feed\FeedProvider;
use App\Services\Pagination\PageRows;

/**
 * Лента главной «По карме»: опубликованные записи по карме автора.
 */
final class KarmaFeed implements FeedProvider
{
    public function __construct(private readonly EntryQuery $entryQuery)
    {
    }

    public const ID = 'karma';

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'plugin.karma.feed_label';
    }

    public function priority(): int
    {
        return 20;
    }

    public function page(int $limit, int $offset): array
    {
        $limit = max(1, $limit);
        $offset = max(0, $offset);

        $rows = Db::run(
            'SELECT ' . EntrySelect::COLUMNS_AUTHOR_COVER . ",
                    COUNT(*) OVER () AS `total` "
            . EntrySelect::JOINS_AUTHOR_COVER . "
             LEFT JOIN `user_karma` k ON k.`user_id` = p.`author_id`
             WHERE " . PublishedScope::where() . "
             ORDER BY COALESCE(k.`score`, 0) DESC, p.`is_pinned` DESC,
                      p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [$limit, $offset]
        )->fetchAll();

        [$entries, $total] = PageRows::split((array) $rows);

        if ($entries === [] && $offset > 0) {
            $total = $this->entryQuery->countPage(PublishedScope::where());
        }

        return [$entries, $total];
    }
}
