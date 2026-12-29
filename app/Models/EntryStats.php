<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Аналитические выборки записей для админки и отчётов: просмотры, вопросы,
 * активность публикаций и данные аудита контента.
 *
 * Получает Database через конструктор (пилот DI-миграции моделей), поэтому
 * не зависит от статического фасада Db и подменяется в тестах.
 */
final class EntryStats
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Опубликованные записи с полями для аудита контента, новые сверху.
     *
     * @return array<int, array<string, mixed>>
     */
    public function publishedForAudit(): array
    {
        [$typeSql, $typeParams] = \App\Services\Content\EntryTypes::feedSql();
        $rows = $this->db->run(
            "SELECT p.`id`, p.`type`, p.`locale`, p.`title`, p.`slug`, p.`excerpt`, p.`cover_id`, p.`content_json`
             FROM `entries` p
             WHERE " . $typeSql . " AND p.`status` = 'published'
               AND p.`deleted_at` IS NULL
             ORDER BY p.`id` DESC",
            $typeParams
        )->fetchAll();

        return (array) $rows;
    }

    /** Сумма просмотров всех не удалённых записей (вариант — только автора). */
    public function totalViews(?int $authorId = null): int
    {
        $sql = 'SELECT COALESCE(SUM(`views`), 0) FROM `entries` WHERE `deleted_at` IS NULL';
        $params = [];
        if ($authorId !== null) {
            $sql .= ' AND `author_id` = ?';
            $params[] = $authorId;
        }

        return (int) $this->db->run($sql, $params)->fetchColumn();
    }

    /**
     * Сводка по вопросам читателей.
     *
     * @return array{total:int,pending:int,published:int}
     */
    public function questionCounts(?int $authorId = null): array
    {
        $sql = "SELECT
                COALESCE(SUM(`deleted_at` IS NULL), 0) AS `total`,
                COALESCE(SUM(`deleted_at` IS NULL AND `status` = 'pending'), 0) AS `pending`,
                COALESCE(SUM(`deleted_at` IS NULL AND `status` = 'published'), 0) AS `published`
             FROM `entries` WHERE `type` = 'question'";
        $params = [];
        if ($authorId !== null) {
            $sql .= ' AND `author_id` = ?';
            $params[] = $authorId;
        }

        $row = $this->db->run($sql, $params)->fetch();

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
    public function publishedByDay(string $from, ?int $authorId = null): array
    {
        $sql = 'SELECT DATE(`published_at`) AS `d`, COUNT(*) AS `c`
             FROM `entries`
             WHERE `status` = \'published\' AND `deleted_at` IS NULL AND `published_at` >= ?';
        $params = [$from . ' 00:00:00'];
        if ($authorId !== null) {
            $sql .= ' AND `author_id` = ?';
            $params[] = $authorId;
        }
        $sql .= ' GROUP BY DATE(`published_at`)';

        return self::daysMap($this->db->run($sql, $params)->fetchAll());
    }

    /**
     * Последние записи (все типы) для дашборда.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recentForAdmin(int $limit, ?int $authorId = null): array
    {
        $sql = 'SELECT `id`, `title`, `slug`, `status`, `published_at`, `created_at`, `type`
             FROM `entries`
             WHERE `deleted_at` IS NULL';
        $params = [];
        if ($authorId !== null) {
            $sql .= ' AND `author_id` = ?';
            $params[] = $authorId;
        }
        $sql .= ' ORDER BY `id` DESC LIMIT ?';
        $params[] = $limit;

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run($sql, $params)->fetchAll();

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
