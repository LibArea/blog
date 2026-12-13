<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Pagination\PageRows;
use App\Services\Pagination\Paginator;


/**
 * Публичные выборки записей: лента, страницы, поиск, архив, похожие.
 */
final class PostQuery
{
    private const PUBLIC_SELECT = "SELECT p.*, u.username AS author_name, m.`path` AS cover_path
        FROM `posts` p
        LEFT JOIN `users` u ON u.`id` = p.`author_id`
        LEFT JOIN `media` m ON m.`id` = p.`cover_id`";

    /** Условие «запись опубликована» с алиасом p. */
    private const PUBLIC_WHERE = "p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL";

    /** То же без алиаса — для запросов без JOIN. */
    private const PUBLIC_WHERE_PLAIN = "`type` = 'post' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL";

    /**
     * Опубликованная запись типа по slug.
     *
     * Один запрос на любой тип: `posts.type` — данные, а не ветка в контроллере.
     *
     * @return array<string, mixed>|null
     */
    public static function findPublishedByType(string $type, string $slug): ?array
    {
        $row = Db::run(
            self::PUBLIC_SELECT . "
             WHERE p.`type` = ? AND p.`slug` = ?
               AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL
             LIMIT 1",
            [$type, $slug]
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Страница записей одного типа.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function publishedByTypePage(string $type, int $limit, int $offset = 0): array
    {
        $rows = Db::run(
            self::PUBLIC_SELECT . "
             WHERE p.`type` = ?
               AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL
             ORDER BY p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [$type, $limit, $offset]
        )->fetchAll();

        return (array) $rows;
    }

    /** Сколько опубликованных записей типа. */
    public static function countPublishedByType(string $type): int
    {
        return (int) Db::run(
            "SELECT COUNT(*) FROM `posts`
             WHERE `type` = ? AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL",
            [$type]
        )->fetchColumn();
    }
    public static function countPublished(): int
    {
        return (int) Db::run(
            "SELECT COUNT(*) FROM `posts`
             WHERE " . self::PUBLIC_WHERE_PLAIN
        )->fetchColumn();
    }

    /**
     * Общее число записей по условию — для пустой страницы за пределами выдачи.
     *
     * `COUNT(*) OVER ()` живёт в строках результата, поэтому на странице без
     * строк total взять неоткуда: без досчёта пагинация показывала «1 страница».
     *
     * @param array<int, int|string> $params
     */
    private static function countPage(string $where, array $params = []): int
    {
        return (int) Db::run(
            "SELECT COUNT(*) FROM `posts` p WHERE " . $where,
            $params
        )->fetchColumn();
    }

    /**
     * Лента опубликованных записей вместе с общим числом — одним запросом.
     *
     * Список и total берутся из одного результата (`COUNT(*) OVER ()`),
     * поэтому не могут разойтись. Возвращает [строки, общее число].
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public static function latestPublishedPage(int $limit, int $offset = 0): array
    {
        $rows = Db::run(
            "SELECT p.*, u.username AS author_name, m.`path` AS cover_path,
                    COUNT(*) OVER () AS `total`
             FROM `posts` p
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE " . self::PUBLIC_WHERE . "
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC
             LIMIT ? OFFSET ?",
            [$limit, $offset]
        )->fetchAll();

        [$posts, $total] = PageRows::split((array) $rows);

        if ($posts === [] && $offset > 0) {
            $total = self::countPage(self::PUBLIC_WHERE);
        }

        return [$posts, $total];
    }

    /**
     * Публикации автора вместе с общим числом — одним запросом.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public static function latestByAuthorPage(int $authorId, int $limit, int $offset = 0): array
    {
        $rows = Db::run(
            "SELECT p.*, u.username AS author_name, m.`path` AS cover_path,
                    COUNT(*) OVER () AS `total`
             FROM `posts` p
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE " . self::PUBLIC_WHERE . " AND (p.`author_id` = ? OR EXISTS (SELECT 1 FROM `post_authors` pa WHERE pa.`post_id` = p.`id` AND pa.`user_id` = ?))
             ORDER BY p.`published_at` DESC
             LIMIT ? OFFSET ?",
            [$authorId, $authorId, $limit, $offset]
        )->fetchAll();

        [$posts, $total] = PageRows::split((array) $rows);

        if ($posts === [] && $offset > 0) {
            $total = self::countPage(
                self::PUBLIC_WHERE . " AND (p.`author_id` = ? OR EXISTS (SELECT 1 FROM `post_authors` pa WHERE pa.`post_id` = p.`id` AND pa.`user_id` = ?))",
                [$authorId, $authorId]
            );
        }

        return [$posts, $total];
    }

    /**
     * Опубликованные посты, последние сверху.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function latestPublished(int $limit, int $offset = 0): array
    {
        $rows = Db::run(
            self::PUBLIC_SELECT . "
             WHERE " . self::PUBLIC_WHERE . "
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC
             LIMIT ? OFFSET ?",
            [$limit, $offset]
        )->fetchAll();

        return (array) $rows;
    }

    /** @return array<string, mixed>|null */
    public static function findBySlug(string $slug): ?array
    {
        $row = Db::run(
            self::PUBLIC_SELECT . "
             WHERE " . self::PUBLIC_WHERE . " AND p.`slug` = ?
             LIMIT 1",
            [$slug]
        )->fetch();

        return $row === false ? null : $row;
    }

    /** Опубликованная запись по id (для реакций и подобных действий).
     * @return array<string, mixed>|null */
    public static function findPublishedById(int $id): ?array
    {
        $row = Db::run(
            self::PUBLIC_SELECT . "
             WHERE p.`id` = ? AND " . self::PUBLIC_WHERE . "
             LIMIT 1",
            [$id]
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Опубликованные записи по списку id, в порядке публикации.
     *
     * Для подборок и серий: id приходят из своей таблицы (метаданные, связи),
     * а фильтр «опубликовано» должен остаться в одном месте.
     *
     * @param array<int, int> $ids
     * @return array<int, array<string, mixed>>
     */
    public static function publishedByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0
        )));

        if ($ids === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));

        $rows = Db::run(
            self::PUBLIC_SELECT . "
             WHERE p.`id` IN (" . $placeholders . ") AND " . self::PUBLIC_WHERE . "
             ORDER BY p.`published_at` ASC, p.`id` ASC",
            $ids
        )->fetchAll();

        return (array) $rows;
    }

    /**
     * Опубликованные страницы для выбора юридического документа.
     *
     * @return array<int, array{id:int, title:string, slug:string}>
     */
    public static function publishedPages(): array
    {
        $rows = Db::run(
            "SELECT `id`, `title`, `slug` FROM `posts`
             WHERE `type` = 'page' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL
             ORDER BY `title` ASC"
        )->fetchAll();

        $pages = [];
        foreach ((array) $rows as $row) {
            $pages[] = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'slug' => (string) $row['slug'],
            ];
        }

        return $pages;
    }

    /** @return array{id:int, title:string, slug:string}|null */
    public static function publishedPage(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }

        $row = Db::run(
            "SELECT `id`, `title`, `slug` FROM `posts`
             WHERE `id` = ? AND `type` = 'page' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL
             LIMIT 1",
            [$id]
        )->fetch();

        if ($row === false) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'slug' => (string) $row['slug'],
        ];
    }

    /** @return array<string, mixed>|null */
    public static function firstPage(): ?array
    {
        $row = Db::run(
            "SELECT `id`, `title`, `slug` FROM `posts`
             WHERE `type` = 'page' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL
             ORDER BY `created_at` ASC, `id` ASC
             LIMIT 1"
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Поиск записей вместе с общим числом совпадений — одним запросом.
     *
     * Список и total берутся из одного результата (COUNT(*) OVER ()),
     * поэтому не могут разойтись. Поддерживает и FULLTEXT, и LIKE-ветки.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public static function searchPage(string $query, int $limit, int $offset = 0): array
    {
        $select = "SELECT p.*, u.username AS author_name, m.`path` AS cover_path,
                    COUNT(*) OVER () AS `total`
             FROM `posts` p
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`";

        // Поиск идёт только по типам, у которых он включён в реестре.
        $types = [];
        foreach (\App\Services\Content\PostTypes::all() as $type => $config) {
            if (\App\Services\Content\PostTypes::inSearch($type)) {
                $types[] = $type;
            }
        }
        if ($types === []) {
            return [[], 0];
        }

        $typePlaceholders = implode(', ', array_fill(0, count($types), '?'));

        $where = "p.`type` IN (" . $typePlaceholders . ") AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL";
        $params = $types;

        if (self::useFulltext($query)) {
            $where .= " AND MATCH(p.`search_text`) AGAINST (?)";
            $params[] = $query;
        } else {
            $like = '%' . self::escapeLike($query) . '%';
            $where .= " AND (p.`title` LIKE ? ESCAPE '\\\\' OR p.`excerpt` LIKE ? ESCAPE '\\\\')";
            $params[] = $like;
            $params[] = $like;
        }

        $rows = Db::run(
            $select . "
             WHERE " . $where . "
             ORDER BY p.`published_at` DESC
             LIMIT ? OFFSET ?",
            [...$params, $limit, $offset]
        )->fetchAll();

        [$posts, $total] = PageRows::split((array) $rows);

        if ($posts === [] && $offset > 0) {
            $total = self::countPage($where, $params);
        }

        return [$posts, $total];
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
        $rows = Db::run(
            "SELECT YEAR(published_at) AS `year`, MONTH(published_at) AS `month`, COUNT(*) AS `cnt`
             FROM `posts`
             WHERE " . self::PUBLIC_WHERE_PLAIN . "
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
            self::PUBLIC_SELECT . "
             WHERE " . self::PUBLIC_WHERE . "
               AND YEAR(p.published_at) = ? AND MONTH(p.published_at) = ?
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC",
            [$year, $month]
        )->fetchAll();

        return (array) $rows;
    }

    /**
     * Похожие записи: совпадение по категории весит больше, чем по тегу
     * (общая категория — 2 балла, общий тег — 1). Если совпадений не хватает
     * до лимита, список добирается свежими публикациями, которых в нём ещё нет.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function related(int $postId, int $limit = 3): array
    {
        $limit = Paginator::clampLimit($limit, 3, 10);

        $related = Db::run(
            "SELECT p.`id`, p.`slug`, p.`title`, p.`excerpt`, p.`content_json`, p.`published_at`, p.`reading_minutes`,
                    m.`path` AS `cover_path`,
                    SUM(IF(t.`taxonomy` = 'category', 2, 1)) AS `shared`
             FROM `term_relationships` tr1
             JOIN `taxonomies` t ON t.`id` = tr1.`taxonomy_id`
             JOIN `term_relationships` tr2
               ON tr2.`taxonomy_id` = tr1.`taxonomy_id` AND tr2.`post_id` <> tr1.`post_id`
             JOIN `posts` p ON p.`id` = tr2.`post_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE tr1.`post_id` = ?
               AND " . self::PUBLIC_WHERE . "
             GROUP BY p.`id`, p.`slug`, p.`title`, p.`excerpt`, p.`content_json`, p.`published_at`, p.`reading_minutes`, m.`path`
             ORDER BY `shared` DESC, p.`published_at` DESC
             LIMIT ?",
            [$postId, $limit]
        )->fetchAll();
        if (count($related) >= $limit) {
            return $related;
        }

        // Добираем свежими публикациями: лучше три ссылки, чем одна.
        $exclude = array_map(static fn (array $row): int => (int) $row['id'], $related);
        $exclude[] = $postId;
        $placeholders = implode(',', array_fill(0, count($exclude), '?'));

        $extra = Db::run(
            "SELECT p.`id`, p.`slug`, p.`title`, p.`excerpt`, p.`content_json`, p.`published_at`, p.`reading_minutes`,
                    m.`path` AS `cover_path`
             FROM `posts` p
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE " . self::PUBLIC_WHERE . " AND p.`id` NOT IN ($placeholders)
             ORDER BY p.`published_at` DESC
             LIMIT ?",
            array_merge($exclude, [$limit - count($related)])
        )->fetchAll();

        return array_merge($related, $extra);
    }

    /**
     * Время последнего изменения среди опубликованных записей — для lastmod главной.
     */
    public static function lastPublishedUpdate(): ?string
    {
        $value = Db::run(
            "SELECT MAX(COALESCE(`updated_at`, `published_at`))
             FROM `posts` WHERE " . self::PUBLIC_WHERE_PLAIN
        )->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** Записи для sitemap: адрес и дата изменения.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * Записи для карты сайта: только типы, у которых включён sitemap.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function sitemapEntries(): array
    {
        $types = [];
        foreach (\App\Services\Content\PostTypes::all() as $type => $config) {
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
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `in_sitemap` = 1 AND `deleted_at` IS NULL
             ORDER BY `published_at` DESC",
            $types
        )->fetchAll();

        return (array) $rows;
    }
}
