<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Разбивка просмотров записей по дням (таблица `post_views_daily`).
 *
 * Итог по всем дням дублируется в `posts.views`; дневной счётчик ведётся
 * отдельно, чтобы не зависеть от `ON UPDATE` дат в записях.
 */
final class EntryViewDaily
{
    private const TABLE = 'entry_views_daily';

    public function __construct(private readonly Database $db)
    {
    }

    /** Засчитать просмотр записи за день (атомарный инкремент). */
    public function increment(int $postId, string $day): void
    {
        $this->db->run(
            'INSERT INTO `' . self::TABLE . '` (`entry_id`, `day`, `views`) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE `views` = `views` + 1',
            [$postId, $day]
        );
    }

    /**
     * Просмотры за сегодня и за последнюю неделю (JOIN на не удалённые записи).
     *
     * @return array{today:int,week:int}
     */
    public function summary(string $today, string $weekStart, ?int $authorId = null): array
    {
        $sql = "SELECT
                COALESCE(SUM(CASE WHEN v.`day` = ? THEN v.`views` ELSE 0 END), 0) AS `today`,
                COALESCE(SUM(v.`views`), 0) AS `week`
             FROM `" . self::TABLE . "` v
             JOIN `entries` p ON p.`id` = v.`entry_id` AND p.`deleted_at` IS NULL
             WHERE v.`day` >= ?";
        $params = [$today, $weekStart];
        if ($authorId !== null) {
            $sql .= ' AND p.`author_id` = ?';
            $params[] = $authorId;
        }

        $daily = $this->db->run($sql, $params)->fetch();

        return [
            'today' => (int) ($daily['today'] ?? 0),
            'week' => (int) ($daily['week'] ?? 0),
        ];
    }

    /**
     * Просмотры по дням (для графика активности).
     *
     * @return array<string, int> дата (Y-m-d) => суммарные просмотры
     */
    public function byDay(string $from, ?int $authorId = null): array
    {
        $sql = 'SELECT v.`day` AS `d`, SUM(v.`views`) AS `c`
             FROM `' . self::TABLE . '` v
             JOIN `entries` p ON p.`id` = v.`entry_id` AND p.`deleted_at` IS NULL
             WHERE v.`day` >= ?';
        $params = [$from];
        if ($authorId !== null) {
            $sql .= ' AND p.`author_id` = ?';
            $params[] = $authorId;
        }
        $sql .= ' GROUP BY v.`day`';

        $result = [];
        foreach ((array) $this->db->run($sql, $params)->fetchAll() as $row) {
            $result[(string) $row['d']] = (int) $row['c'];
        }

        return $result;
    }
}
