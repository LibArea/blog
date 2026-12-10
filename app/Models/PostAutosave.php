<?php

declare(strict_types=1);

namespace App\Models;

use Hleb\Base\Model;

/**
 * Автосохранение черновика: одна запись на пост, перезаписывается.
 */
final class PostAutosave extends Model
{
    private const TABLE = 'post_autosaves';

    /** @param array<string, mixed> $data */
    public static function save(int $postId, array $data, ?int $userId): void
    {
        Db::run(
            'INSERT INTO `' . self::TABLE . '` (`post_id`, `user_id`, `title`, `excerpt`, `content_json`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
                `user_id` = VALUES(`user_id`),
                `title` = VALUES(`title`),
                `excerpt` = VALUES(`excerpt`),
                `content_json` = VALUES(`content_json`),
                `updated_at` = NOW()',
            [
                $postId,
                $userId,
                mb_substr((string) ($data['title'] ?? ''), 0, 255),
                $data['excerpt'] ?? null,
                $data['content_json'] ?? null,
            ]
        );
    }

    /** @return array<string, mixed>|null */
    public static function get(int $postId): ?array
    {
        $row = Db::run('SELECT * FROM `' . self::TABLE . '` WHERE `post_id` = ? LIMIT 1', [$postId])->fetch();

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

    public static function clear(int $postId): void
    {
        Db::run('DELETE FROM `' . self::TABLE . '` WHERE `post_id` = ?', [$postId]);
    }
}
