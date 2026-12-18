<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Журнал аудита действий в админке (таблица `audit_logs`).
 *
 * Хранит, кто (id, имя, роль), что (код действия), объект, детали и IP.
 */
final class AuditLog
{
    private const TABLE = 'audit_logs';

    private const COLUMNS = '`id`, `user_id`, `username`, `role`, `ip_address`, `action`, `description`, `category`, `payload`, `created_at`';

    /**
     * Добавить запись в журнал.
     *
     * @param array{
     *     user_id: ?int, username: string, role: string, ip_address: string,
     *     action: string, description: string, category: string, payload: ?string
     * } $row
     */
    public static function log(array $row): void
    {
        Db::run(
            'INSERT INTO `' . self::TABLE . '`
                (`user_id`, `username`, `role`, `ip_address`, `action`, `description`, `category`, `payload`, `created_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())',
            [
                $row['user_id'],
                mb_substr($row['username'], 0, 100),
                mb_substr($row['role'], 0, 20),
                mb_substr($row['ip_address'], 0, 45),
                mb_substr($row['action'], 0, 100),
                $row['description'],
                $row['category'],
                $row['payload'],
            ]
        );
    }

    /**
     * Последние записи журнала, новые сверху.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function latest(int $limit = 100, int $offset = 0): array
    {
        $rows = Db::run(
            'SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` ORDER BY `id` DESC LIMIT ? OFFSET ?',
            [$limit, $offset]
        )->fetchAll();

        return $rows;
    }

    public static function count(): int
    {
        return (int) Db::run('SELECT COUNT(*) FROM `' . self::TABLE . '`')->fetchColumn();
    }

    /** Удалить записи старше заданного числа дней. Возвращает число удалённых строк. */
    public static function purgeOld(int $days): int
    {
        return (int) Db::run(
            'DELETE FROM `' . self::TABLE . '` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL ? DAY)',
            [$days]
        )->rowCount();
    }
}
