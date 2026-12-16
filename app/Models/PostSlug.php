<?php

declare(strict_types=1);

namespace App\Models;

use Hleb\Base\Model;

/**
 * Прежние адреса записей: при смене slug старый адрес запоминается и
 * отвечает 301 на текущий, а новый контент не занимает чужой прежний адрес.
 */
final class PostSlug extends Model
{
    private const TABLE = 'post_slugs';

    /** Запомнить прежний slug записи после смены адреса. */
    public static function remember(int $postId, string $oldSlug, string $newSlug): void
    {
        $oldSlug = trim($oldSlug);
        $newSlug = trim($newSlug);

        if ($postId < 1 || $oldSlug === '' || $oldSlug === $newSlug) {
            return;
        }

        // Возврат к прежнему адресу: он снова текущий, редиректить с него не нужно.
        Db::run('DELETE FROM `' . self::TABLE . '` WHERE `post_id` = ? AND `slug` = ?', [$postId, $newSlug]);
        Db::run(
            'INSERT INTO `' . self::TABLE . '` (`slug`, `post_id`, `created_at`) VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE `post_id` = VALUES(`post_id`)',
            [$oldSlug, $postId]
        );
    }

    /** Занят ли адрес в истории прежних slug (с учётом владельца, если он известен). */
    public static function exists(string $slug, ?int $ownerId = null): bool
    {
        if ($ownerId !== null) {
            return Db::run(
                'SELECT 1 FROM `' . self::TABLE . '` WHERE `slug` = ? AND `post_id` <> ? LIMIT 1',
                [$slug, $ownerId]
            )->fetch() !== false;
        }

        return Db::run('SELECT 1 FROM `' . self::TABLE . '` WHERE `slug` = ? LIMIT 1', [$slug])->fetch() !== false;
    }

    /**
     * Опубликованная запись, которой раньше принадлежал адрес.
     *
     * @return array{id:int,type:string,slug:string}|null
     */
    public static function target(string $slug): ?array
    {
        $row = Db::run(
            'SELECT p.`id`, p.`type`, p.`slug`
               FROM `' . self::TABLE . '` s
               JOIN `posts` p ON p.`id` = s.`post_id`
              WHERE s.`slug` = ? AND p.`status` = \'published\'
                AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
                AND p.`deleted_at` IS NULL
              LIMIT 1',
            [$slug]
        )->fetch();

        if (!is_array($row) || $row === [] || (string) ($row['slug'] ?? '') === $slug) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'type' => (string) $row['type'],
            'slug' => (string) $row['slug'],
        ];
    }
}
