<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Архив, карта сайта и дата последнего обновления публикаций.
 */
final class PostArchive
{
    /** Список годов и месяцев публикаций для архива.
     * @return array<int, array<string, mixed>> */
    public static function months(): array
    {
        $rows = Db::run(
            "SELECT YEAR(published_at) AS `year`, MONTH(published_at) AS `month`, COUNT(*) AS `cnt`
             FROM `posts`
             WHERE " . PostQuery::PUBLIC_WHERE_PLAIN . "
             GROUP BY YEAR(published_at), MONTH(published_at)
             ORDER BY `year` DESC, `month` DESC"
        )->fetchAll();

        return (array) $rows;
    }

    /** Посты за конкретный месяц.
     * @return array<int, array<string, mixed>> */
    public static function byYearMonth(int $year, int $month): array
    {
        $rows = Db::run(
            PostQuery::PUBLIC_SELECT . "
             WHERE " . PostQuery::PUBLIC_WHERE . "
               AND YEAR(p.published_at) = ? AND MONTH(p.published_at) = ?
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC, p.`id` DESC",
            [$year, $month]
        )->fetchAll();

        return (array) $rows;
    }

    /**
     * Время последнего изменения среди опубликованных записей — для lastmod главной.
     */
    public static function lastUpdate(): ?string
    {
        $value = Db::run(
            "SELECT MAX(COALESCE(`updated_at`, `published_at`))
             FROM `posts` WHERE " . PostQuery::PUBLIC_WHERE_PLAIN
        )->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Записи для карты сайта: только типы, у которых включён sitemap.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function sitemapEntries(): array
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

        $rows = Db::run(
            "SELECT `type`, `slug`, `updated_at`, `published_at` FROM `posts`
             WHERE `type` IN (" . $placeholders . ")
               AND `status` = 'published'
               AND `visibility` = 'public'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `in_sitemap` = 1 AND `deleted_at` IS NULL
             ORDER BY `published_at` DESC, `id` DESC",
            $types
        )->fetchAll();

        return (array) $rows;
    }
}
