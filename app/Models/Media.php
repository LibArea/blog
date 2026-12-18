<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Медиафайлы (изображения): загруженные в uploads/ и учтённые в таблице `media`.
 */
final class Media
{
    private const TABLE = 'media';

    private const COLUMNS = '`id`, `disk`, `user_id`, `purpose`, `path`, `mime`, `width`, `height`, `bytes`, `alt`, `created_at`';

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

        return Db::lastId();
    }

    /**
     * Все медиа (для библиотеки), новые сверху.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function all(int $limit = 60, int $offset = 0): array
    {
        $rows = Db::run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` ORDER BY `id` DESC LIMIT ? OFFSET ?",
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
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "`" . $where . " ORDER BY `id` DESC LIMIT ? OFFSET ?",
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
        $row = Db::run("SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` WHERE `id` = ? LIMIT 1", [$id])->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Все медиа в исходном порядке (для экспорта контента).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function allForExport(): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::run("SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` ORDER BY `id` ASC")->fetchAll();

        return $rows;
    }

    /** id файла по пути (или null, если его ещё нет) — для импорта. */
    public static function findIdByPath(string $path): ?int
    {
        $row = Db::run("SELECT `id` FROM `" . self::TABLE . "` WHERE `path` = ? LIMIT 1", [$path])->fetch();

        return is_array($row) && $row !== [] ? (int) $row['id'] : null;
    }

    /**
     * Все медиа (id и путь) в исходном порядке — для конвертации в WebP.
     *
     * @return array<int, array{id:int, path:string}>
     */
    public static function allPaths(): array
    {
        /** @var array<int, array{id:int, path:string}> $rows */
        $rows = Db::run(
            "SELECT `id`, `path` FROM `" . self::TABLE . "` ORDER BY `id`"
        )->fetchAll();

        return $rows;
    }

    /**
     * Перезаписать поля файла после конвертации (путь и размеры).
     *
     * @param array{path:string,width:int,height:int,bytes:int,mime:string} $image
     */
    public static function updateOptimized(int $id, array $image): void
    {
        Db::run(
            "UPDATE `" . self::TABLE . "` SET `path` = ?, `mime` = ?, `width` = ?, `height` = ?, `bytes` = ? WHERE `id` = ?",
            [$image['path'], $image['mime'], $image['width'], $image['height'], $image['bytes'], $id]
        );
    }

    /**
     * Создать файл при импорте контента (дата из архива). Возвращает id.
     *
     * @param array<string, mixed> $data
     */
    public static function importCreate(array $data): int
    {
        Db::run(
            "INSERT INTO `" . self::TABLE . "` (`disk`, `user_id`, `purpose`, `path`, `mime`, `width`, `height`, `bytes`, `alt`, `created_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $data['disk'] ?? 'local',
                isset($data['user_id']) ? (int) $data['user_id'] : null,
                $data['purpose'] ?? 'post',
                $data['path'],
                $data['mime'] ?? 'application/octet-stream',
                $data['width'] ?? 0,
                $data['height'] ?? 0,
                $data['bytes'] ?? 0,
                $data['alt'] ?? '',
                $data['created_at'] ?? date('Y-m-d H:i:s'),
            ]
        );

        return Db::lastId();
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
