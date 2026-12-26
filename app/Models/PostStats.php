<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Аналитические выборки записей для админки и отчётов: просмотры, вопросы,
 * активность публикаций и данные аудита контента.
 *
 * Вынесены из PostQuery, чтобы публичные выборки не смешивались со сводками
 * дашборда.
 */
final class PostStats
{
    /**
     * Опубликованные записи с полями для аудита контента, новые сверху.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function publishedForAudit(): array
    {
        $rows = Db::run(
            "SELECT p.`id`, p.`title`, p.`slug`, p.`excerpt`, p.`cover_id`, p.`content_json`
             FROM `posts` p
             WHERE p.`type` = 'post' AND p.`status` = 'published'
               AND p.`deleted_at` IS NULL
             ORDER BY p.`id` DESC"
        )->fetchAll();

        return (array) $rows;
    }

    /** Сумма просмотров всех не удалённых записей (вариант — только автора). */
    public static function totalViews(?int $authorId = null): int
    {
        $sql = 'SELECT COALESCE(SUM(`views`), 0) FROM `posts` WHERE `deleted_at` IS NULL';
        $params = [];
        if ($authorId !== null) {
            $sql .= ' AND `author_id` = ?';
            $params[] = $authorId;
        }

        return (int) Db::run($sql, $params)->fetchColumn();
    }

    /**
     * Сводка по вопросам читателей.
     *
     * @return array{total:int,pending:int,published:int}
     */
    public static function questionCounts(?int $authorId = null): array
    {
        $sql = "SELECT
                COALESCE(SUM(`deleted_at` IS NULL), 0) AS `total`,
                COALESCE(SUM(`deleted_at` IS NULL AND `status` = 'pending'), 0) AS `pending`,
                COALESCE(SUM(`deleted_at` IS NULL AND `status` = 'published'), 0) AS `published`
             FROM `posts` WHERE `type` = 'question'";
        $params = [];
        if ($authorId !== null) {
            $sql .= ' AND `author_id` = ?';
            $params[] = $authorId;
        }

        $row = Db::run($sql, $params)->fetch();

        return [
            'total' => (int) ($row['total'] ?? 0),
            'pending' => (int) ($row['pending'] ?? 0),
            'published' => (int) ($row['published'] ?? 0),
        ];
    }

    /**
     * Опубликованные записи по дням для графика активности.
     *
     * @return array<string, int> дата (Y-m-d) => число записей
     */
    public static function publishedByDay(string $from, ?int $authorId = null): array
    {
        $sql = 'SELECT DATE(`published_at`) AS `d`, COUNT(*) AS `c`
             FROM `posts`
             WHERE `status` = \'published\' AND `deleted_at` IS NULL AND `published_at` >= ?';
        $params = [$from . ' 00:00:00'];
        if ($authorId !== null) {
            $sql .= ' AND `author_id` = ?';
            $params[] = $authorId;
        }
        $sql .= ' GROUP BY DATE(`published_at`)';

        return self::daysMap(Db::run($sql, $params)->fetchAll());
    }

    /**
     * Последние записи (все типы) для дашборда.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function recentForAdmin(int $limit, ?int $authorId = null): array
    {
        $sql = 'SELECT `id`, `title`, `slug`, `status`, `published_at`, `created_at`, `type`
             FROM `posts`
             WHERE `deleted_at` IS NULL';
        $params = [];
        if ($authorId !== null) {
            $sql .= ' AND `author_id` = ?';
            $params[] = $authorId;
        }
        $sql .= ' ORDER BY `id` DESC LIMIT ?';
        $params[] = $limit;

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::run($sql, $params)->fetchAll();

        return $rows;
    }

    /**
     * Строки вида дата=>счётчик из запроса DATE()/COUNT.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, int>
     */
    private static function daysMap(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['d']] = (int) $row['c'];
        }

        return $result;
    }
}
