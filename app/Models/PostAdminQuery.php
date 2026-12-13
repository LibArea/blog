<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Pagination\PageRows;

/**
 * Админские выборки записей: списки, счётчики, корзина, отложенные публикации.
 */
final class PostAdminQuery
{
    /**
     * Запись по id без ограничений по статусу — для админки.
     *
     * @return array<string, mixed>|null
     */
    public static function findById(int $id): ?array
    {
        $row = Db::run(
            "SELECT p.*, u.username AS author_name, m.`path` AS cover_path
             FROM `posts` p
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE p.`id` = ? AND p.`deleted_at` IS NULL
             LIMIT 1",
            [$id]
        )->fetch();

        return $row === false ? null : $row;
    }

    /** Тип записи по id, включая записи в корзине; null — записи нет. */
    public static function typeOf(int $id): ?string
    {
        $type = Db::run("SELECT `type` FROM `posts` WHERE `id` = ? LIMIT 1", [$id])->fetchColumn();

        return is_string($type) && $type !== '' ? $type : null;
    }

    /** Пост для редактирования в админке (включая неопубликованные).
     * @return array<string, mixed>|null */
    public static function findForEdit(int $id): ?array
    {
        $row = Db::run(
            "SELECT p.*, m.`path` AS cover_path
             FROM `posts` p
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE p.`id` = ? AND p.`deleted_at` IS NULL LIMIT 1",
            [$id]
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Ближайшие отложенные публикации (по дате), для блока на дашборде.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function scheduledUpcoming(int $days = 7, int $limit = 10, ?int $authorId = null): array
    {
        $days = max(1, min(60, $days));
        $limit = max(1, min(50, $limit));
        $author = $authorId !== null
            ? ' AND (`author_id` = ' . $authorId . ' OR EXISTS (SELECT 1 FROM `post_authors` pa WHERE pa.`post_id` = `posts`.`id` AND pa.`user_id` = ' . $authorId . '))'
            : '';

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::run(
            "SELECT `id`, `type`, `title`, `slug`, `published_at`
             FROM `posts`
             WHERE `status` = 'published' AND `deleted_at` IS NULL
               AND `published_at` IS NOT NULL AND `published_at` > NOW()
               AND `published_at` <= DATE_ADD(NOW(), INTERVAL " . $days . " DAY)"
            . $author . "
             ORDER BY `published_at` ASC
             LIMIT " . $limit
        )->fetchAll();

        return $rows;
    }

    /**
     * Короткий список записей и страниц для выпадающих списков в админке.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function titlesForSelect(int $limit = 100): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::run(
            "SELECT `id`, `title`, `type`, `status`
             FROM `posts`
             WHERE `deleted_at` IS NULL
             ORDER BY `updated_at` DESC, `id` DESC
             LIMIT " . max(1, min(300, $limit))
        )->fetchAll();

        return $rows;
    }

/**
     * Список постов админки вместе с общим числом под фильтром — одним запросом.
     *
     * total берётся из того же результата через COUNT(*) OVER (), поэтому список
     * и счётчик не могут разойтись.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public static function adminPage(string $type = 'post', string $query = '', string $status = 'all', int $limit = 50, int $offset = 0, ?int $authorId = null): array
    {
        [$where, $params] = self::adminWhere($type, $query, $status, $authorId);

        $rows = Db::run(
            "SELECT p.*, u.username AS author_name, m.`path` AS cover_path,
                    COUNT(*) OVER () AS `total`
             FROM `posts` p
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             $where
             ORDER BY p.`created_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            array_merge($params, [$limit, $offset])
        )->fetchAll();

        [$posts, $total] = PageRows::split((array) $rows);

        // Пустая страница за пределами выдачи: COUNT(*) OVER () не с чем вернуть.
        if ($posts === [] && $offset > 0) {
            $total = (int) Db::run(
                "SELECT COUNT(*) FROM `posts` p $where",
                $params
            )->fetchColumn();
        }

        return [$posts, $total];
    }

    /** Счётчики по статусам — для вкладок списка.
     * @return array<string, int> */
    public static function adminCounts(string $type = 'post', ?int $authorId = null): array
    {
        $sql = "SELECT COUNT(*) AS `all`,
                    COALESCE(SUM(`status` = 'draft'), 0) AS `draft`,
                    COALESCE(SUM(`status` = 'pending'), 0) AS `pending`,
                    COALESCE(SUM(`status` = 'published' AND (`published_at` IS NULL OR `published_at` <= NOW())), 0) AS `published`,
                    COALESCE(SUM(`status` = 'published' AND `published_at` > NOW()), 0) AS `scheduled`
             FROM `posts`
             WHERE `type` = ? AND `deleted_at` IS NULL";
        $params = [$type];
        if ($authorId !== null) {
            $sql .= ' AND (`author_id` = ? OR EXISTS (SELECT 1 FROM `post_authors` pa WHERE pa.`post_id` = `posts`.`id` AND pa.`user_id` = ?))';
            $params[] = $authorId;
            $params[] = $authorId;
        }
        $row = Db::run($sql, $params)->fetch();

        return [
            'all' => (int) ($row['all'] ?? 0),
            'published' => (int) ($row['published'] ?? 0),
            'scheduled' => (int) ($row['scheduled'] ?? 0),
            'draft' => (int) ($row['draft'] ?? 0),
            'pending' => (int) ($row['pending'] ?? 0),
            'deleted' => self::countTrashed($type, $authorId),
        ];
    }

    /** @return array{0:string,1:array<int, int|string>} */
    private static function adminWhere(string $type, string $query, string $status, ?int $authorId = null): array
    {
        $where = 'WHERE p.`type` = ?' . ($status === 'deleted' ? ' AND p.`deleted_at` IS NOT NULL' : ' AND p.`deleted_at` IS NULL');
        $params = [$type];

        if ($authorId !== null) {
            $where .= ' AND (p.`author_id` = ? OR EXISTS (SELECT 1 FROM `post_authors` pa WHERE pa.`post_id` = p.`id` AND pa.`user_id` = ?))';
            $params[] = $authorId;
            $params[] = $authorId;
        }

        if ($status === 'pending') {
            $where .= ' AND p.`status` = ?';
            $params[] = 'pending';
        } elseif ($status === 'scheduled') {
            $where .= ' AND p.`status` = ? AND p.`published_at` IS NOT NULL AND p.`published_at` > NOW()';
            $params[] = 'published';
        } elseif ($status === 'published') {
            $where .= ' AND p.`status` = ? AND (p.`published_at` IS NULL OR p.`published_at` <= NOW())';
            $params[] = 'published';
        } elseif ($status === 'draft') {
            $where .= ' AND p.`status` = ?';
            $params[] = 'draft';
        }

        $query = trim($query);
        if ($query !== '') {
            $like = '%' . $query . '%';
            $where .= ' AND (p.`title` LIKE ? OR p.`excerpt` LIKE ? OR p.`slug` LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        return [$where, $params];
    }

    /**
     * Корзина: записи с deleted_at, с автором и обложкой.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public static function trashedPage(int $limit = 100, int $offset = 0, ?int $authorId = null, string $type = 'post'): array
    {
        $where = 'WHERE p.`deleted_at` IS NOT NULL AND p.`type` = ?';
        $params = [$type];
        if ($authorId !== null) {
            $where .= ' AND (p.`author_id` = ? OR EXISTS (SELECT 1 FROM `post_authors` pa WHERE pa.`post_id` = p.`id` AND pa.`user_id` = ?))';
            $params[] = $authorId;
            $params[] = $authorId;
        }
        $rows = Db::run(
            "SELECT p.*, u.username AS author_name,
                    COUNT(*) OVER () AS `total`
             FROM `posts` p
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             $where
             ORDER BY p.`deleted_at` DESC
             LIMIT ? OFFSET ?",
            array_merge($params, [$limit, $offset])
        )->fetchAll();

        [$posts, $total] = PageRows::split((array) $rows);

        if ($posts === [] && $offset > 0) {
            $total = self::countTrashed($type, $authorId);
        }

        return [$posts, $total];
    }

    public static function countTrashed(string $type = 'post', ?int $authorId = null): int
    {
        $sql = 'SELECT COUNT(*) FROM `posts` WHERE `deleted_at` IS NOT NULL AND `type` = ?';
        $params = [$type];
        if ($authorId !== null) {
            $sql .= ' AND (`author_id` = ? OR EXISTS (SELECT 1 FROM `post_authors` pa WHERE pa.`post_id` = `posts`.`id` AND pa.`user_id` = ?))';
            $params[] = $authorId;
            $params[] = $authorId;
        }

        return (int) Db::run($sql, $params)->fetchColumn();
    }

    /** Тип и автор записи, включая корзину: для проверки прав. */
    /** @return array{id:int,type:string,author_id:int}|null */
    public static function accessRow(int $id): ?array
    {
        $row = Db::run('SELECT `id`, `type`, `author_id` FROM `posts` WHERE `id` = ? LIMIT 1', [$id])->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'type' => (string) $row['type'],
            'author_id' => (int) $row['author_id'],
        ];
    }
}
