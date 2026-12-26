<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Архив, карта сайта и дата последнего обновления публикаций.
 */
final class PostArchive
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Список годов и месяцев публикаций для архива.
     * @param array{sql: string, params: array<int, mixed>}|null $condition условие видимости
     * @return array<int, array<string, mixed>> */
    public function months(?array $condition = null): array
    {
        [$localeSql, $localeParams] = PostQuery::localeCondition();
        if ($condition === null) {
            $where = PublishedScope::where() . $localeSql;
            $params = $localeParams;
        } else {
            $where = "p.`type` = 'post' AND " . $condition['sql'] . $localeSql;
            $params = [...$condition['params'], ...$localeParams];
        }

        $rows = $this->db->run(
            "SELECT YEAR(p.`published_at`) AS `year`, MONTH(p.`published_at`) AS `month`, COUNT(*) AS `cnt`
             FROM `posts` p
             WHERE " . $where . "
             GROUP BY YEAR(p.`published_at`), MONTH(p.`published_at`)
             ORDER BY `year` DESC, `month` DESC",
            $params
        )->fetchAll();

        return (array) $rows;
    }

    /** Посты за конкретный месяц.
     * @param array{sql: string, params: array<int, mixed>}|null $condition условие видимости
     * @return array<int, array<string, mixed>> */
    public function byYearMonth(int $year, int $month, ?array $condition = null): array
    {
        [$localeSql, $localeParams] = PostQuery::localeCondition();
        if ($condition === null) {
            $where = PublishedScope::where() . $localeSql;
            $params = $localeParams;
        } else {
            $where = "p.`type` = 'post' AND " . $condition['sql'] . $localeSql;
            $params = [...$condition['params'], ...$localeParams];
        }

        $rows = $this->db->run(
            PostQuery::PUBLIC_SELECT . "
             WHERE " . $where . "
               AND YEAR(p.published_at) = ? AND MONTH(p.published_at) = ?
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC, p.`id` DESC",
            [...$params, $year, $month]
        )->fetchAll();

        return (array) $rows;
    }

    /**
     * Время последнего изменения среди опубликованных записей — для lastmod главной.
     */
    public function lastUpdate(): ?string
    {
        $value = $this->db->run(
            "SELECT MAX(COALESCE(`updated_at`, `published_at`))
             FROM `posts` WHERE " . PublishedScope::where('')
        )->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Записи для карты сайта: только типы, у которых включён sitemap.
     *
     * @return array<int, array<string, mixed>>
     */
    public function sitemapEntries(): array
    {
        $types = [];
        foreach (\App\Services\Content\PostTypes::publicTypes() as $type => $config) {
            if (\App\Services\Content\PostTypes::inSitemap($type)) {
                $types[] = $type;
            }
        }

        if ($types === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($types), '?'));

        $rows = $this->db->run(
            "SELECT `type`, `locale`, `slug`, `updated_at`, `published_at` FROM `posts`
             WHERE `type` IN (" . $placeholders . ")
               AND " . PublishedScope::where('', null) . "
               AND `price` = 0 AND `in_sitemap` = 1
             ORDER BY `published_at` DESC, `id` DESC",
            $types
        )->fetchAll();

        return (array) $rows;
    }
}
