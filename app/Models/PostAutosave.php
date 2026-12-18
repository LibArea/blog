<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Автосохранение черновика: у каждого редактора свой черновик записи
 * (post_id + user_id), иначе соавторы перезаписывают друг друга.
 */
final class PostAutosave
{
    private const TABLE = 'post_autosaves';

    private const COLUMNS = '`post_id`, `user_id`, `title`, `excerpt`, `content_json`, `updated_at`';

    /** @param array<string, mixed> $data */
    public static function save(int $postId, array $data, ?int $userId): void
    {
        Db::run(
            'INSERT INTO `' . self::TABLE . '` (`post_id`, `user_id`, `title`, `excerpt`, `content_json`, `updated_at`)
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
    public static function get(int $postId, ?int $userId = null): ?array
    {
        if ($userId !== null) {
            $row = Db::run(
                'SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` WHERE `post_id` = ? AND `user_id` = ? LIMIT 1',
                [$postId, $userId]
            )->fetch();
        } else {
            $row = Db::run(
                'SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` WHERE `post_id` = ? ORDER BY `updated_at` DESC, `user_id` ASC LIMIT 1',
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
    public static function clear(int $postId, ?int $userId = null): void
    {
        if ($userId !== null) {
            Db::run(
                'DELETE FROM `' . self::TABLE . '` WHERE `post_id` = ? AND `user_id` = ?',
                [$postId, $userId]
            );

            return;
        }

        Db::run('DELETE FROM `' . self::TABLE . '` WHERE `post_id` = ?', [$postId]);
    }

    /** Удалить автосохранения старше заданного числа дней. Возвращает число удалённых строк. */
    public static function purgeOld(int $days): int
    {
        return (int) Db::run(
            'DELETE FROM `' . self::TABLE . '` WHERE `updated_at` < DATE_SUB(NOW(), INTERVAL ? DAY)',
            [$days]
        )->rowCount();
    }
}
