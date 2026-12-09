<?php

declare(strict_types=1);

namespace App\Models;

use Hleb\Static\DB;

/**
 * Публичные выборки записей: лента, страницы, поиск, архив, похожие.
 */
final class PostQuery
{
    private const PUBLIC_SELECT = "SELECT p.*, u.username AS author_name, m.`path` AS cover_path
        FROM `posts` p
        LEFT JOIN `users` u ON u.`id` = p.`author_id`
        LEFT JOIN `media` m ON m.`id` = p.`cover_id`";

    public static function countPublished(): int
    {
        return (int) DB::run(
            "SELECT COUNT(*) FROM `posts`
             WHERE `type` = 'post' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL"
        )->fetchColumn();
    }

    /** Число опубликованных постов автора. */
    public static function countByAuthor(int $authorId): int
    {
        return (int) DB::run(
            "SELECT COUNT(*) FROM `posts`
             WHERE `type` = 'post' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL AND `author_id` = ?",
            [$authorId]
        )->fetchColumn();
    }

    /**
     * Опубликованные посты автора, последние сверху.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function latestByAuthor(int $authorId, int $limit, int $offset = 0): array
    {
        $rows = DB::run(
            self::PUBLIC_SELECT . "
             WHERE p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL AND p.`author_id` = ?
             ORDER BY p.`published_at` DESC
             LIMIT ? OFFSET ?",
            [$authorId, $limit, $offset]
        )->fetchAll();

        return (array) $rows;
    }

    /** @return array<int, array<string, mixed>> */
    public static function latestPublished(int $limit, int $offset = 0): array
    {
        $rows = DB::run(
            self::PUBLIC_SELECT . "
             WHERE p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC
             LIMIT ? OFFSET ?",
            [$limit, $offset]
        )->fetchAll();

        return (array) $rows;
    }

    /** @return array<string, mixed>|null */
    public static function findBySlug(string $slug): ?array
    {
        $row = DB::run(
            self::PUBLIC_SELECT . "
             WHERE p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL AND p.`slug` = ?
             LIMIT 1",
            [$slug]
        )->fetch();

        return $row === false ? null : $row;
    }

    /** Опубликованная запись по id (для реакций и подобных действий).
     * @return array<string, mixed>|null */
    public static function findPublishedById(int $id): ?array
    {
        $row = DB::run(
            self::PUBLIC_SELECT . "
             WHERE p.`id` = ? AND p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL
             LIMIT 1",
            [$id]
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Самая первая созданная опубликованная страница: её показывают в навигации
     * темы как постоянный раздел сайта.
     *
     * @return array<string, mixed>|null
     */
    public static function firstPage(): ?array
    {
        $row = DB::run(
            "SELECT `id`, `title`, `slug` FROM `posts`
             WHERE `type` = 'page' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL
             ORDER BY `created_at` ASC, `id` ASC
             LIMIT 1"
        )->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public static function findPageBySlug(string $slug): ?array
    {
        $row = DB::run(
            "SELECT * FROM `posts`
             WHERE `type` = 'page' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL AND `slug` = ?
             LIMIT 1",
            [$slug]
        )->fetch();

        return $row === false ? null : $row;
    }

    public static function countSearch(string $query): int
    {
        if (self::useFulltext($query)) {
            $stmt = DB::run(
                "SELECT COUNT(*) FROM `posts`
                 WHERE `type` = 'post' AND `status` = 'published'
                   AND `published_at` IS NOT NULL AND `published_at` <= NOW()
                   AND `deleted_at` IS NULL
                   AND MATCH(`search_text`) AGAINST (?)",
                [$query]
            );

            return (int) $stmt->fetchColumn();
        }

        $like = '%' . self::escapeLike($query) . '%';

        return (int) DB::run(
            "SELECT COUNT(*) FROM `posts`
             WHERE `type` = 'post' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL
               AND (title LIKE ? ESCAPE '\\\\' OR excerpt LIKE ? ESCAPE '\\\\')",
            [$like, $like]
        )->fetchColumn();
    }

    /** @return array<int, array<string, mixed>> */
    public static function search(string $query, int $limit, int $offset = 0): array
    {
        if (self::useFulltext($query)) {
            $rows = DB::run(
                self::PUBLIC_SELECT . "
                 WHERE p.`type` = 'post' AND p.`status` = 'published'
                   AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
                   AND p.`deleted_at` IS NULL
                   AND MATCH(p.`search_text`) AGAINST (?)
                 ORDER BY p.`published_at` DESC
                 LIMIT ? OFFSET ?",
                [$query, $limit, $offset]
            )->fetchAll();

            return (array) $rows;
        }

        $like = '%' . self::escapeLike($query) . '%';

        $rows = DB::run(
            self::PUBLIC_SELECT . "
             WHERE p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL
               AND (p.`title` LIKE ? ESCAPE '\\\\' OR p.`excerpt` LIKE ? ESCAPE '\\\\')
             ORDER BY p.`published_at` DESC
             LIMIT ? OFFSET ?",
            [$like, $like, $limit, $offset]
        )->fetchAll();

        return (array) $rows;
    }

    /**
     * Использовать ли FULLTEXT: ngram-парсер требует ≥2 символов.
     * Короткие запросы (1 символ) обрабатываются экранированным LIKE.
     */
    private static function useFulltext(string $query): bool
    {
        return mb_strlen(trim($query)) >= 2;
    }

    /**
     * Экранирует спецсимволы LIKE, чтобы «100%» искал дословно,
     * а не как любую строку.
     */
    private static function escapeLike(string $value): string
    {
        return addcslashes($value, "\\%_");
    }

    /** Список годов и месяцев публикаций для архива.
     * @return array<int, array<string, mixed>> */
    public static function archiveMonths(): array
    {
        $rows = DB::run(
            "SELECT YEAR(published_at) AS `year`, MONTH(published_at) AS `month`, COUNT(*) AS `cnt`
             FROM `posts`
             WHERE `type` = 'post' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL
             GROUP BY YEAR(published_at), MONTH(published_at)
             ORDER BY `year` DESC, `month` DESC"
        )->fetchAll();

        return (array) $rows;
    }

    /** Посты за конкретный месяц.
     * @return array<int, array<string, mixed>> */
    public static function byYearMonth(int $year, int $month): array
    {
        $rows = DB::run(
            self::PUBLIC_SELECT . "
             WHERE p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL
               AND YEAR(p.published_at) = ? AND MONTH(p.published_at) = ?
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC",
            [$year, $month]
        )->fetchAll();

        return (array) $rows;
    }

    /**
     * Похожие записи: сначала по общим категориям и тегам, затем —
     * последние опубликованные, если совпадений нет.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function related(int $postId, int $limit = 3): array
    {
        $rows = DB::run(
            "SELECT p.`id`, p.`slug`, p.`title`, p.`excerpt`, p.`content_json`, p.`published_at`, p.`reading_minutes`,
                    m.`path` AS `cover_path`,
                    COUNT(*) AS `shared`
             FROM `term_relationships` tr1
             JOIN `term_relationships` tr2
               ON tr2.`taxonomy_id` = tr1.`taxonomy_id` AND tr2.`post_id` <> tr1.`post_id`
             JOIN `posts` p ON p.`id` = tr2.`post_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE tr1.`post_id` = ?
               AND p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL
             GROUP BY p.`id`, p.`slug`, p.`title`, p.`excerpt`, p.`content_json`, p.`published_at`, p.`reading_minutes`, m.`path`
             ORDER BY `shared` DESC, p.`published_at` DESC
             LIMIT ?",
            [$postId, $limit]
        )->fetchAll();

        if (is_array($rows) && $rows !== []) {
            return $rows;
        }

        $rows = DB::run(
            "SELECT p.`id`, p.`slug`, p.`title`, p.`excerpt`, p.`content_json`, p.`published_at`, p.`reading_minutes`,
                    m.`path` AS `cover_path`
             FROM `posts` p
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL AND p.`id` <> ?
             ORDER BY p.`published_at` DESC
             LIMIT ?",
            [$postId, $limit]
        )->fetchAll();

        return (array) $rows;
    }

    /** Записи для sitemap: адрес и дата изменения.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function sitemapEntries(): array
    {
        $rows = DB::run(
            "SELECT `slug`, `updated_at`, `published_at` FROM `posts`
             WHERE `type` = 'post' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL
             UNION ALL
             SELECT `slug`, `updated_at`, `published_at` FROM `posts`
             WHERE `type` = 'page' AND `status` = 'published'
               AND `in_sitemap` = 1 AND `deleted_at` IS NULL
             ORDER BY `published_at` DESC"
        )->fetchAll();

        return (array) $rows;
    }
}
