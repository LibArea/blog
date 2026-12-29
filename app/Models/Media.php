<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Медиафайлы (изображения): загруженные в uploads/ и учтённые в таблице `media`.
 */
final class Media
{
    private const TABLE = 'media';

    private const COLUMNS = '`id`, `disk`, `user_id`, `purpose`, `path`, `mime`, `width`, `height`, `bytes`, `alt`, `created_at`';

    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): int
    {
        $this->db->run(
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

        return $this->db->lastId();
    }

    /**
     * Все медиа (для библиотеки), новые сверху.
     *
     * @return array<int, array<string, mixed>>
     */
    public function all(int $limit = 60, int $offset = 0, ?int $ownerId = null): array
    {
        if ($ownerId !== null) {
            $rows = $this->db->run(
                "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` WHERE `user_id` = ? ORDER BY `id` DESC LIMIT ? OFFSET ?",
                [$ownerId, $limit, $offset]
            )->fetchAll();

            return (array) $rows;
        }

        $rows = $this->db->run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` ORDER BY `id` DESC LIMIT ? OFFSET ?",
            [$limit, $offset]
        )->fetchAll();

        return (array) $rows;
    }

    public function count(?int $ownerId = null): int
    {
        if ($ownerId !== null) {
            return (int) $this->db->run(
                "SELECT COUNT(*) FROM `" . self::TABLE . "` WHERE `user_id` = ?",
                [$ownerId]
            )->fetchColumn();
        }

        return (int) $this->db->run("SELECT COUNT(*) FROM `" . self::TABLE . "`")->fetchColumn();
    }

    /**
     * Поиск по имени файла и alt — для выбора обложки.
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(?string $query, int $limit = 24, int $offset = 0, ?int $ownerId = null): array
    {
        [$where, $params] = self::searchWhere($query, $ownerId);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "`" . $where . " ORDER BY `id` DESC LIMIT ? OFFSET ?",
            [...$params, $limit, $offset]
        )->fetchAll();

        return $rows;
    }

    public function countSearch(?string $query, ?int $ownerId = null): int
    {
        [$where, $params] = self::searchWhere($query, $ownerId);

        return (int) $this->db->run("SELECT COUNT(*) FROM `" . self::TABLE . "`" . $where, $params)->fetchColumn();
    }

    /**
     * @return array{0: string, 1: array<int, string|int>}
     */
    private static function searchWhere(?string $query, ?int $ownerId = null): array
    {
        $where = [];
        $params = [];

        if ($ownerId !== null) {
            $where[] = '`user_id` = ?';
            $params[] = $ownerId;
        }

        $query = trim((string) $query);
        if ($query !== '') {
            $like = '%' . addcslashes($query, "\\%_") . '%';
            $where[] = "(`path` LIKE ? ESCAPE '\\\\' OR `alt` LIKE ? ESCAPE '\\\\')";
            $params[] = $like;
            $params[] = $like;
        }

        return [$where === [] ? '' : ' WHERE ' . implode(' AND ', $where), $params];
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->db->run("SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` WHERE `id` = ? LIMIT 1", [$id])->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Все медиа в исходном порядке (для экспорта контента).
     *
     * @return array<int, array<string, mixed>>
     */
    public function allForExport(): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run("SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` ORDER BY `id` ASC")->fetchAll();

        return $rows;
    }

    /** id файла по пути (или null, если его ещё нет) — для импорта. */
    public function findIdByPath(string $path): ?int
    {
        $row = $this->db->run("SELECT `id` FROM `" . self::TABLE . "` WHERE `path` = ? LIMIT 1", [$path])->fetch();

        return is_array($row) && $row !== [] ? (int) $row['id'] : null;
    }

    /**
     * Все медиа (id и путь) в исходном порядке — для конвертации в WebP.
     *
     * @return array<int, array{id:int, path:string}>
     */
    public function allPaths(): array
    {
        /** @var array<int, array{id:int, path:string}> $rows */
        $rows = $this->db->run(
            "SELECT `id`, `path` FROM `" . self::TABLE . "` ORDER BY `id`"
        )->fetchAll();

        return $rows;
    }

    /**
     * Перезаписать поля файла после конвертации (путь и размеры).
     *
     * @param array{path:string,width:int,height:int,bytes:int,mime:string} $image
     */
    public function updateOptimized(int $id, array $image): void
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `path` = ?, `mime` = ?, `width` = ?, `height` = ?, `bytes` = ? WHERE `id` = ?",
            [$image['path'], $image['mime'], $image['width'], $image['height'], $image['bytes'], $id]
        );
    }

    /**
     * Создать файл при импорте контента (дата из архива). Возвращает id.
     *
     * @param array<string, mixed> $data
     */
    public function importCreate(array $data): int
    {
        $this->db->run(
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

        return $this->db->lastId();
    }

    public function delete(int $id): void
    {
        $this->db->run("DELETE FROM `" . self::TABLE . "` WHERE `id` = ?", [$id]);
    }

    /** Обновить alt-текст файла. */
    public function updateAlt(int $id, ?string $alt): bool
    {
        if ($id <= 0) {
            return false;
        }

        $alt = trim((string) $alt);
        $alt = $alt === '' ? null : mb_substr($alt, 0, 255);

        $this->db->run("UPDATE `" . self::TABLE . "` SET `alt` = ? WHERE `id` = ?", [$alt, $id]);

        return true;
    }

    /** Сколько пользователей используют файл как аватар. */
    public function usedAsAvatar(int $id): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `users` WHERE `avatar_id` = ? AND `deleted_at` IS NULL",
            [$id]
        )->fetchColumn();
    }

    public function usedInEntries(int $id, string $path): int
    {
        $path = trim($path);
        if ($path === '') {
            return 0;
        }

        $like = '%' . addcslashes($path, "\\%_") . '%';

        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `entries`
             WHERE `deleted_at` IS NULL
               AND (`cover_id` = ? OR `content_json` LIKE ? ESCAPE '\\\\')",
            [$id, $like]
        )->fetchColumn();
    }

    /** Совместимость: прежнее имя usedInEntries(). */
    public function usedInPosts(int $id, string $path): int
    {
        return $this->usedInEntries($id, $path);
    }
}
