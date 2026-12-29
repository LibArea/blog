<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Архив, карта сайта и дата последнего обновления публикаций.
 */
final class EntryArchive
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Список годов и месяцев публикаций для архива.
     * @param array{sql: string, params: array<int, mixed>}|null $condition условие видимости
     * @return array<int, array<string, mixed>> */
    public function months(?array $condition = null): array
    {
        $typeSql = \App\Services\Content\EntryTypes::feedSql();
        [$localeSql, $localeParams] = EntryQuery::localeCondition();
        if ($condition === null) {
            $where = $typeSql[0] . ' AND ' . PublishedScope::where('p', null) . $localeSql;
            $params = [...$typeSql[1], ...$localeParams];
        } else {
            $where = $typeSql[0] . ' AND ' . $condition['sql'] . $localeSql;
            $params = [...$typeSql[1], ...$condition['params'], ...$localeParams];
        }

        $rows = $this->db->run(
            "SELECT YEAR(p.`published_at`) AS `year`, MONTH(p.`published_at`) AS `month`, COUNT(*) AS `cnt`
             FROM `entries` p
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
        $typeSql = \App\Services\Content\EntryTypes::feedSql();
        [$localeSql, $localeParams] = EntryQuery::localeCondition();
        if ($condition === null) {
            $where = $typeSql[0] . ' AND ' . PublishedScope::where('p', null) . $localeSql;
            $params = [...$typeSql[1], ...$localeParams];
        } else {
            $where = $typeSql[0] . ' AND ' . $condition['sql'] . $localeSql;
            $params = [...$typeSql[1], ...$condition['params'], ...$localeParams];
        }

        $rows = $this->db->run(
            EntryQuery::PUBLIC_SELECT . "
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
        [$typeSql, $typeParams] = \App\Services\Content\EntryTypes::feedSql();
        $value = $this->db->run(
            "SELECT MAX(COALESCE(p.`updated_at`, p.`published_at`))
             FROM `entries` p WHERE " . $typeSql . ' AND ' . PublishedScope::where('p', null),
            $typeParams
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
        foreach (\App\Services\Content\EntryTypes::publicTypes() as $type => $config) {
            if (\App\Services\Content\EntryTypes::inSitemap($type)) {
                $types[] = $type;
            }
        }

        if ($types === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($types), '?'));

        $rows = $this->db->run(
            "SELECT `type`, `locale`, `slug`, `updated_at`, `published_at` FROM `entries`
             WHERE `type` IN (" . $placeholders . ")
               AND " . PublishedScope::where('', null) . "
               AND `price` = 0 AND `in_sitemap` = 1
             ORDER BY `published_at` DESC, `id` DESC",
            $types
        )->fetchAll();

        return (array) $rows;
    }
}
