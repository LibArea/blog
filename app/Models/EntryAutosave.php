<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Автосохранение черновика: у каждого редактора свой черновик записи
 * (entry_id + user_id), иначе соавторы перезаписывают друг друга.
 */
final class EntryAutosave
{
    private const TABLE = 'entry_autosaves';

    private const COLUMNS = '`entry_id` AS `entry_id`, `user_id`, `title`, `excerpt`, `content_json`, `updated_at`';

    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $data */
    public function save(int $postId, array $data, ?int $userId): void
    {
        $this->db->run(
            'INSERT INTO `' . self::TABLE . '` (`entry_id`, `user_id`, `title`, `excerpt`, `content_json`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
                `title` = VALUES(`title`),
                `excerpt` = VALUES(`excerpt`),
                `content_json` = VALUES(`content_json`),
                `updated_at` = NOW()',
            [
                $postId,
                (int) ($userId ?? 0),
                mb_substr((string) ($data['title'] ?? ''), 0, 255),
                $data['excerpt'] ?? null,
                $data['content_json'] ?? null,
            ]
        );
    }

    /**
     * Черновик редактора или (без $userId) самый свежий черновик записи.
     *
     * @return array<string, mixed>|null
     */
    public function get(int $postId, ?int $userId = null): ?array
    {
        if ($userId !== null) {
            $row = $this->db->run(
                'SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` WHERE `entry_id` = ? AND `user_id` = ? LIMIT 1',
                [$postId, $userId]
            )->fetch();
        } else {
            $row = $this->db->run(
                'SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` WHERE `entry_id` = ? ORDER BY `updated_at` DESC, `user_id` ASC LIMIT 1',
                [$postId]
            )->fetch();
        }

        if (!is_array($row) || $row === []) {
            return null;
        }

        // Черновик без блоков бесполезен и опасен: его применение затрёт тело поста.
        $decoded = json_decode((string) ($row['content_json'] ?? ''), true);
        if (!is_array($decoded) || !isset($decoded['blocks']) || $decoded['blocks'] === []) {
            return null;
        }

        return $row;
    }

    /**
     * Удалить черновик записи: только редактора ($userId) или все, если не указан.
     */
    public function clear(int $postId, ?int $userId = null): void
    {
        if ($userId !== null) {
            $this->db->run(
                'DELETE FROM `' . self::TABLE . '` WHERE `entry_id` = ? AND `user_id` = ?',
                [$postId, $userId]
            );

            return;
        }

        $this->db->run('DELETE FROM `' . self::TABLE . '` WHERE `entry_id` = ?', [$postId]);
    }

    /** Удалить автосохранения старше заданного числа дней. Возвращает число удалённых строк. */
    public function purgeOld(int $days): int
    {
        return (int) $this->db->run(
            'DELETE FROM `' . self::TABLE . '` WHERE `updated_at` < DATE_SUB(NOW(), INTERVAL ? DAY)',
            [$days]
        )->rowCount();
    }
}
