<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Журнал аудита действий в админке (таблица `audit_logs`).
 *
 * Хранит, кто (id, имя, роль), что (код действия), объект, детали и IP.
 */
final class AuditLog
{
    private const TABLE = 'audit_logs';

    private const COLUMNS = '`id`, `user_id`, `username`, `role`, `ip_address`, `action`, `description`, `category`, `payload`, `created_at`';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Добавить запись в журнал.
     *
     * @param array{
     *     user_id: ?int, username: string, role: string, ip_address: string,
     *     action: string, description: string, category: string, payload: ?string
     * } $row
     */
    public function log(array $row): void
    {
        $this->db->run(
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
    public function latest(int $limit = 100, int $offset = 0): array
    {
        $rows = $this->db->run(
            'SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` ORDER BY `id` DESC LIMIT ? OFFSET ?',
            [$limit, $offset]
        )->fetchAll();

        return $rows;
    }

    public function count(): int
    {
        return (int) $this->db->run('SELECT COUNT(*) FROM `' . self::TABLE . '`')->fetchColumn();
    }

    /** Удалить записи старше заданного числа дней. Возвращает число удалённых строк. */
    public function purgeOld(int $days): int
    {
        return (int) $this->db->run(
            'DELETE FROM `' . self::TABLE . '` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL ? DAY)',
            [$days]
        )->rowCount();
    }
}
