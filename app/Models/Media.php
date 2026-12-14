<?php

declare(strict_types=1);

namespace App\Models;

use Hleb\Base\Model;

/**
 * Медиафайлы (изображения): загруженные в uploads/ и учтённые в таблице `media`.
 */
final class Media extends Model
{
    private const TABLE = 'media';

    /** @param array<string, mixed> $data */
    public static function create(array $data): int
    {
        Db::run(
            "INSERT INTO `" . self::TABLE . "`
             (`disk`, `user_id`, `purpose`, `path`, `mime`, `width`, `height`, `bytes`, `alt`, `created_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())",
            [
                $data['disk'] ?? 'local',
                isset($data['user_id']) ? (int) $data['user_id'] : null,
                $data['purpose'] ?? 'post',
                $data['path'],
                $data['mime'] ?? null,
                $data['width'] ?? null,
                $data['height'] ?? null,
                $data['bytes'] ?? null,
                $data['alt'] ?? null,
            ]
        );

        return (int) \Hleb\Static\DB::getPdoInstance()->lastInsertId();
    }

    /**
     * Все медиа (для библиотеки), новые сверху.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function all(int $limit = 60, int $offset = 0): array
    {
        $rows = Db::run(
            "SELECT * FROM `" . self::TABLE . "` ORDER BY `id` DESC LIMIT ? OFFSET ?",
            [$limit, $offset]
        )->fetchAll();

        return $rows;
    }

    public static function count(): int
    {
        return (int) Db::run("SELECT COUNT(*) FROM `" . self::TABLE . "`")->fetchColumn();
    }

    /**
     * Поиск по имени файла и alt — для выбора обложки.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function search(?string $query, int $limit = 24, int $offset = 0): array
    {
        [$where, $params] = self::searchWhere($query);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::run(
            "SELECT * FROM `" . self::TABLE . "`" . $where . " ORDER BY `id` DESC LIMIT ? OFFSET ?",
            [...$params, $limit, $offset]
        )->fetchAll();

        return $rows;
    }

    public static function countSearch(?string $query): int
    {
        [$where, $params] = self::searchWhere($query);

        return (int) Db::run("SELECT COUNT(*) FROM `" . self::TABLE . "`" . $where, $params)->fetchColumn();
    }

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    private static function searchWhere(?string $query): array
    {
        $query = trim((string) $query);
        if ($query === '') {
            return ['', []];
        }

        $like = '%' . addcslashes($query, "\\%_") . '%';

        return [
            " WHERE (`path` LIKE ? ESCAPE '\\\\' OR `alt` LIKE ? ESCAPE '\\\\')",
            [$like, $like],
        ];
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        $row = Db::run("SELECT * FROM `" . self::TABLE . "` WHERE `id` = ? LIMIT 1", [$id])->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    public static function delete(int $id): void
    {
        Db::run("DELETE FROM `" . self::TABLE . "` WHERE `id` = ?", [$id]);
    }

    /** Обновить alt-текст файла. */
    public static function updateAlt(int $id, ?string $alt): bool
    {
        if ($id <= 0) {
            return false;
        }

        $alt = trim((string) $alt);
        $alt = $alt === '' ? null : mb_substr($alt, 0, 255);

        Db::run("UPDATE `" . self::TABLE . "` SET `alt` = ? WHERE `id` = ?", [$alt, $id]);

        return true;
    }

    /**
     * Сколько записей ссылаются на файл: обложкой или картинкой в тексте.
     * Удалять файл, который где-то используется, нельзя.
     */
    /** Сколько пользователей используют файл как аватар. */
    public static function usedAsAvatar(int $id): int
    {
        return (int) Db::run(
            "SELECT COUNT(*) FROM `users` WHERE `avatar_id` = ? AND `deleted_at` IS NULL",
            [$id]
        )->fetchColumn();
    }

    public static function usedInPosts(int $id, string $path): int
    {
        $path = trim($path);
        if ($path === '') {
            return 0;
        }

        $like = '%' . addcslashes($path, "\\%_") . '%';

        return (int) Db::run(
            "SELECT COUNT(*) FROM `posts`
             WHERE `deleted_at` IS NULL
               AND (`cover_id` = ? OR `content_json` LIKE ? ESCAPE '\\\\')",
            [$id, $like]
        )->fetchColumn();
    }
}
