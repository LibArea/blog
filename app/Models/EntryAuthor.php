<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Соавторы записей.
 *
 * Владелец записи хранится в posts.author_id и в этой таблице не дублируется.
 * role оставлен на будущее (редактор, переводчик), сейчас пишется `coauthor`.
 */
final class EntryAuthor
{
    public const TABLE = 'entry_authors';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Соавторы одной записи.
     *
     * @return array<int, array{id:int, username:string, role:string}>
     */
    public function forPost(int $postId): array
    {
        $rows = $this->db->run(
            "SELECT u.`id`, u.`username`, pa.`role`
             FROM `" . self::TABLE . "` pa
             JOIN `users` u ON u.`id` = pa.`user_id`
             WHERE pa.`entry_id` = ?
             ORDER BY u.`username` ASC",
            [$postId]
        )->fetchAll();

        $authors = [];
        foreach ((array) $rows as $row) {
            $authors[] = [
                'id' => (int) $row['id'],
                'username' => (string) $row['username'],
                'role' => (string) ($row['role'] ?? 'coauthor'),
            ];
        }

        return $authors;
    }

    /**
     * Соавторы для набора записей — одна выборка на страницу.
     *
     * @param array<int, int> $postIds
     * @return array<int, array<int, array{id:int, username:string, role:string}>>
     */
    public function forPosts(array $postIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $postIds))));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->run(
            "SELECT pa.`entry_id` AS `entry_id`, u.`id`, u.`username`, pa.`role`
             FROM `" . self::TABLE . "` pa
             JOIN `users` u ON u.`id` = pa.`user_id`
             WHERE pa.`entry_id` IN ($placeholders)
             ORDER BY u.`username` ASC",
            $ids
        )->fetchAll();

        $result = [];
        foreach ((array) $rows as $row) {
            $result[(int) $row['entry_id']][] = [
                'id' => (int) $row['id'],
                'username' => (string) $row['username'],
                'role' => (string) ($row['role'] ?? 'coauthor'),
            ];
        }

        return $result;
    }

    public function isCoAuthor(int $postId, int $userId): bool
    {
        if ($postId < 1 || $userId < 1) {
            return false;
        }

        return (bool) $this->db->run(
            "SELECT 1 FROM `" . self::TABLE . "` WHERE `entry_id` = ? AND `user_id` = ? LIMIT 1",
            [$postId, $userId]
        )->fetchColumn();
    }

    /**
     * Заменить список соавторов записи.
     *
     * Владелец и несуществующие id отбрасываются, дубликаты схлопываются,
     * сохраняется не больше 50 участников.
     *
     * @param array<int, mixed> $userIds
     */
    public function sync(int $postId, array $userIds, int $ownerId = 0): void
    {
        $clean = [];
        foreach ($userIds as $userId) {
            $userId = (int) $userId;
            if ($userId > 0 && $userId !== $ownerId) {
                $clean[$userId] = true;
            }
        }

        $ids = array_slice(array_keys($clean), 0, 50);
        $valid = [];
        if ($ids !== []) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $rows = $this->db->run(
                "SELECT `id` FROM `users` WHERE `id` IN ($placeholders)",
                $ids
            )->fetchAll();
            foreach ((array) $rows as $row) {
                $valid[] = (int) $row['id'];
            }
        }

        $this->db->run("DELETE FROM `" . self::TABLE . "` WHERE `entry_id` = ?", [$postId]);

        if ($valid === []) {
            return;
        }

        $placeholders = [];
        $params = [];
        foreach ($valid as $userId) {
            $placeholders[] = '(?, ?, ?)';
            array_push($params, $postId, $userId, 'coauthor');
        }

        $this->db->run(
            "INSERT INTO `" . self::TABLE . "` (`entry_id`, `user_id`, `role`) VALUES " . implode(', ', $placeholders),
            $params
        );
    }

    /**
     * Все соавторы в исходном порядке — для экспорта контента.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allForExport(): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run(
            "SELECT `entry_id` AS `entry_id`, `user_id`, `role` FROM `" . self::TABLE . "` ORDER BY `entry_id`, `user_id`"
        )->fetchAll();

        return $rows;
    }

    /** Добавить соавтора записи (INSERT IGNORE). */
    public function attach(int $postId, int $userId, string $role = 'coauthor'): void
    {
        $this->db->run(
            "INSERT IGNORE INTO `" . self::TABLE . "` (`entry_id`, `user_id`, `role`) VALUES (?, ?, ?)",
            [$postId, $userId, $role]
        );
    }
}
