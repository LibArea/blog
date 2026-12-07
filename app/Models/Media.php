<?php

declare(strict_types=1);

namespace App\Models;

use Hleb\Base\Model;
use Hleb\Static\DB;

/**
 * Медиафайлы (изображения): загруженные в uploads/ и учтённые в таблице `media`.
 */
final class Media extends Model
{
    private const TABLE = 'media';

    public static function create(array $data): int
    {
        DB::run(
            "INSERT INTO `" . self::TABLE . "`
             (`disk`, `path`, `mime`, `width`, `height`, `bytes`, `alt`, `created_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())",
            [
                $data['disk'] ?? 'local',
                $data['path'],
                $data['mime'] ?? null,
                $data['width'] ?? null,
                $data['height'] ?? null,
                $data['bytes'] ?? null,
                $data['alt'] ?? null,
            ]
        );

        return (int) DB::run("SELECT LAST_INSERT_ID() AS `id`")->fetch()['id'];
    }

    /** Все медиа (для библиотеки), новые сверху. */
    public static function all(int $limit = 60, int $offset = 0): array
    {
        $rows = DB::run(
            "SELECT * FROM `" . self::TABLE . "` ORDER BY `id` DESC LIMIT ? OFFSET ?",
            [$limit, $offset]
        )->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    public static function count(): int
    {
        return (int) DB::run("SELECT COUNT(*) FROM `" . self::TABLE . "`")->fetchColumn();
    }

    public static function find(int $id): ?array
    {
        $row = DB::run("SELECT * FROM `" . self::TABLE . "` WHERE `id` = ? LIMIT 1", [$id])->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    public static function delete(int $id): void
    {
        DB::run("DELETE FROM `" . self::TABLE . "` WHERE `id` = ?", [$id]);
    }

    /**
     * Сколько записей ссылаются на файл: обложкой или картинкой в тексте.
     * Удалять файл, который где-то используется, нельзя.
     */
    public static function usedInPosts(int $id, string $path): int
    {
        $path = trim($path);
        if ($path === '') {
            return 0;
        }

        $like = '%' . addcslashes($path, "\\%_") . '%';

        return (int) DB::run(
            "SELECT COUNT(*) FROM `posts`
             WHERE `deleted_at` IS NULL
               AND (`cover_id` = ? OR `content_json` LIKE ? ESCAPE '\\\\')",
            [$id, $like]
        )->fetchColumn();
    }
}