<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Сообщения с формы обратной связи.
 *
 * Хранятся в базе; админы читают их в разделе «Сообщения» и получают
 * уведомление на сайте. Писем не отправляем.
 */
final class ContactMessage
{
    private const TABLE = 'contact_messages';

    private const COLUMNS = '`id`, `user_id`, `name`, `email`, `subject`, `message`, `ip_address`, `user_agent`, `is_read`, `created_at`';

    /** Предельная длина сообщения. */
    public const MAX_LENGTH = 5000;

    /** Минимальная длина сообщения. */
    public const MIN_LENGTH = 10;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Сохранить сообщение, возвращает id.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $this->db->run(
            "INSERT INTO `" . self::TABLE . "`
             (`user_id`, `name`, `email`, `subject`, `message`, `ip_address`, `user_agent`, `created_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())",
            [
                isset($data['user_id']) ? (int) $data['user_id'] : null,
                mb_substr(trim((string) ($data['name'] ?? '')), 0, 100),
                mb_substr(trim((string) ($data['email'] ?? '')), 0, 150),
                mb_substr(trim((string) ($data['subject'] ?? '')), 0, 200),
                mb_substr(trim((string) ($data['message'] ?? '')), 0, self::MAX_LENGTH),
                mb_substr((string) ($data['ip_address'] ?? ''), 0, 45),
                mb_substr((string) ($data['user_agent'] ?? ''), 0, 255),
            ]
        );

        return $this->db->lastId();
    }

    /**
     * Сообщения для админки, новые сверху.
     *
     * @return array<int, array<string, mixed>>
     */
    public function latest(int $limit = 50, int $offset = 0): array
    {
        $rows = $this->db->run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` ORDER BY `id` DESC LIMIT ? OFFSET ?",
            [$limit, $offset]
        )->fetchAll();

        return (array) $rows;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->db->run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` WHERE `id` = ? LIMIT 1",
            [$id]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    public function countAll(): int
    {
        return (int) $this->db->run("SELECT COUNT(*) FROM `" . self::TABLE . "`")->fetchColumn();
    }

    public function countUnread(): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "` WHERE `is_read` = 0"
        )->fetchColumn();
    }

    public function markRead(int $id): bool
    {
        $statement = $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `is_read` = 1 WHERE `id` = ? AND `is_read` = 0",
            [$id]
        );

        return $statement->rowCount() > 0;
    }

    public function markAllRead(): int
    {
        return $this->db->run("UPDATE `" . self::TABLE . "` SET `is_read` = 1 WHERE `is_read` = 0")->rowCount();
    }

    public function delete(int $id): void
    {
        $this->db->run("DELETE FROM `" . self::TABLE . "` WHERE `id` = ?", [$id]);
    }

    /** Удалить старые сообщения — вызывается из обслуживания. */
    public function purge(int $days = 365): int
    {
        return $this->db->run(
            "DELETE FROM `" . self::TABLE . "` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL ? DAY)",
            [$days]
        )->rowCount();
    }
}
