<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * История изменений поста: снимок заголовка, описания, контента и SEO-полей.
 */
final class EntryRevision
{
    private const TABLE = 'entry_revisions';

    private const COLUMNS = '`id`, `entry_id` AS `entry_id`, `title`, `excerpt`, `content_json`, `seo_title`, `seo_description`, `created_by`, `reason`, `created_at`';

    /** Сколько версий хранить на пост. */
    public const KEEP = 20;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Сохранить снимок текущего состояния поста.
     *
     * Дубликаты подряд не пишутся: если контент и заголовок не изменились с прошлой
     * версии, новая запись не создаётся.
     *
     * @param array<string, mixed> $post
     */
    public function snapshot(int $postId, array $post, ?int $userId, string $reason = 'save'): void
    {
        $last = $this->db->run(
            'SELECT `title`, `excerpt`, `content_json`, `seo_title`, `seo_description`
             FROM `' . self::TABLE . '` WHERE `entry_id` = ? ORDER BY `id` DESC LIMIT 1',
            [$postId]
        )->fetch();

        $title = (string) ($post['title'] ?? '');
        $content = (string) ($post['content_json'] ?? '');

        $same = is_array($last)
            && (string) $last['title'] === $title
            && (string) ($last['excerpt'] ?? '') === (string) ($post['excerpt'] ?? '')
            && (string) $last['content_json'] === $content
            && (string) ($last['seo_title'] ?? '') === (string) ($post['seo_title'] ?? '')
            && (string) ($last['seo_description'] ?? '') === (string) ($post['seo_description'] ?? '');

        if ($same) {
            return;
        }

        $reason = in_array($reason, ['save', 'restore', 'autosave', 'create'], true) ? $reason : 'save';

        $this->db->run(
            'INSERT INTO `' . self::TABLE . '`
                (`entry_id`, `title`, `excerpt`, `content_json`,
                 `seo_title`, `seo_description`, `created_by`, `reason`, `created_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())',
            [
                $postId,
                $title,
                $post['excerpt'] ?? null,
                $post['content_json'] ?? null,
                $post['seo_title'] ?? null,
                $post['seo_description'] ?? null,
                $userId,
                $reason,
            ]
        );

        $this->prune($postId);
    }

    /** @return array<int, array<string, mixed>> */
    public function forPost(int $postId, int $limit = self::KEEP): array
    {
        $rows = $this->db->run(
            'SELECT r.`id`, r.`title`, r.`content_json`, r.`reason`, r.`created_at`, u.`username`
             FROM `' . self::TABLE . '` r
             LEFT JOIN `users` u ON u.`id` = r.`created_by`
             WHERE r.`entry_id` = ?
             ORDER BY r.`id` DESC
             LIMIT ?',
            [$postId, $limit]
        )->fetchAll();

        if (!is_array($rows)) {
            return [];
        }

        foreach ($rows as &$row) {
            $raw = (string) ($row['content_json'] ?? '');
            $data = json_decode($raw, true);
            $row['blocks'] = is_array($data) && isset($data['blocks']) && is_array($data['blocks'])
                ? count($data['blocks'])
                : 0;
            $row['bytes'] = strlen($raw);
        }
        unset($row);

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->db->run('SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` WHERE `id` = ? LIMIT 1', [$id])->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /** Оставить только последние KEEP версий. */
    public function prune(int $postId, int $keep = self::KEEP): void
    {
        $ids = $this->db->run(
            'SELECT `id` FROM `' . self::TABLE . '` WHERE `entry_id` = ? ORDER BY `id` DESC LIMIT 1000 OFFSET ' . max(1, $keep),
            [$postId]
        )->fetchAll();

        if (!is_array($ids) || $ids === []) {
            return;
        }

        $old = array_map(static fn (array $row): int => (int) $row['id'], $ids);
        $placeholders = implode(',', array_fill(0, count($old), '?'));

        $this->db->run('DELETE FROM `' . self::TABLE . '` WHERE `id` IN (' . $placeholders . ')', $old);
    }

    /** Удалить все версии поста (например, при удалении самого поста). */
    public function deleteForPost(int $postId): void
    {
        $this->db->run('DELETE FROM `' . self::TABLE . '` WHERE `entry_id` = ?', [$postId]);
    }
}
