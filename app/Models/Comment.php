<?php

declare(strict_types=1);

namespace App\Models;

use Hleb\Base\Model;
use Hleb\Static\DB;

/**
 * Комментарии к постам.
 *
 * Статусы: pending (на модерации), approved (опубликован), spam.
 * Поддерживается вложенность через parent_id.
 */
final class Comment extends Model
{
    private const TABLE = 'comments';

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_SPAM = 'spam';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_SPAM];

    /** Одобренные комментарии поста (плоский список, по времени). */
    public static function approvedForPost(int $postId): array
    {
        $rows = DB::run(
            "SELECT c.*, u.username AS user_name
             FROM `" . self::TABLE . "` c
             LEFT JOIN `users` u ON u.`id` = c.`user_id`
             WHERE c.`post_id` = ? AND c.`status` = ?
             ORDER BY c.`created_at` ASC, c.`id` ASC",
            [$postId, self::STATUS_APPROVED]
        )->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    /**
     * Построить дерево из плоского списка комментариев (по parent_id).
     *
     * @return array<int, array> корневые узлы с вложенным ключом children
     */
    public static function tree(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $byId = [];
        $childrenOf = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $byId[$id] = $row;
            $childrenOf[$id] = [];
        }

        $roots = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $pid = $row['parent_id'] !== null ? (int) $row['parent_id'] : 0;
            if ($pid !== 0 && isset($byId[$pid])) {
                $childrenOf[$pid][] = $id;
            } else {
                $roots[] = $id;
            }
        }

        $build = static function (int $id) use (&$build, $childrenOf, $byId): array {
            $node = $byId[$id];
            $node['children'] = array_map($build, $childrenOf[$id]);

            return $node;
        };

        return array_map($build, $roots);
    }

    /** Найти комментарий по id. */
    public static function find(int $id): ?array
    {
        $row = DB::run(
            "SELECT `id`, `post_id`, `parent_id`, `status` FROM `" . self::TABLE . "` WHERE `id` = ? LIMIT 1",
            [$id]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Глубина комментария: у корневого — 1, у ответа — на единицу больше.
     */
    public static function depth(int $id): int
    {
        $depth = 1;
        $guard = 0;
        $cursor = $id;

        while ($guard++ < 50) {
            $row = DB::run(
                "SELECT `parent_id` FROM `" . self::TABLE . "` WHERE `id` = ? LIMIT 1",
                [$cursor]
            )->fetch();

            $parent = is_array($row) ? ($row['parent_id'] ?? null) : null;
            if ($parent === null) {
                break;
            }
            $depth++;
            $cursor = (int) $parent;
        }

        return $depth;
    }

    /**
     * Предок комментария на нужной глубине (или null, если такой нет).
     */
    public static function ancestorAtDepth(int $id, int $targetDepth): ?int
    {
        if ($targetDepth < 1) {
            return null;
        }

        $current = $id;
        $depth = self::depth($id);

        while ($depth > $targetDepth) {
            $row = DB::run(
                "SELECT `parent_id` FROM `" . self::TABLE . "` WHERE `id` = ? LIMIT 1",
                [$current]
            )->fetch();

            if (!is_array($row) || $row['parent_id'] === null) {
                return null;
            }
            $current = (int) $row['parent_id'];
            $depth--;
        }

        return $depth === $targetDepth ? $current : null;
    }

    /** Создать комментарий, возвращает id. */
    public static function create(array $data): int    {
        DB::run(
            "INSERT INTO `" . self::TABLE . "`
             (`post_id`, `parent_id`, `user_id`, `author_name`, `author_email`,
              `content`, `status`, `ip_address`, `user_agent`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())",
            [
                $data['post_id'],
                $data['parent_id'] ?? null,
                $data['user_id'] ?? null,
                $data['author_name'] ?? null,
                $data['author_email'] ?? null,
                $data['content'],
                $data['status'] ?? self::STATUS_PENDING,
                $data['ip_address'] ?? null,
                $data['user_agent'] ?? null,
            ]
        );

        return (int) DB::run("SELECT LAST_INSERT_ID() AS `id`")->fetch()['id'];
    }

    /** Комментарии для админки (с заголовком поста), опционально по статусу. */
    public static function forAdmin(?string $status, int $limit = 50, int $offset = 0): array
    {
        $sql = "SELECT c.*, p.`title` AS post_title, p.`slug` AS post_slug,
                       u.`username` AS user_name
                FROM `" . self::TABLE . "` c
                LEFT JOIN `posts` p ON p.`id` = c.`post_id`
                LEFT JOIN `users` u ON u.`id` = c.`user_id`";
        $params = [];

        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $sql .= " WHERE c.`status` = ?";
            $params[] = $status;
        }

        $sql .= " ORDER BY c.`created_at` DESC, c.`id` DESC LIMIT ? OFFSET ?";
        $params[] = $limit;
        $params[] = $offset;

        $rows = DB::run($sql, $params)->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    /** Счётчики по статусам (для бейджей в админке). */
    public static function counts(): array
    {
        $rows = DB::run(
            "SELECT `status`, COUNT(*) AS cnt FROM `" . self::TABLE . "` GROUP BY `status`"
        )->fetchAll();

        $out = [self::STATUS_PENDING => 0, self::STATUS_APPROVED => 0, self::STATUS_SPAM => 0];
        foreach ((array) $rows as $row) {
            $out[(string) $row['status']] = (int) $row['cnt'];
        }

        return $out;
    }

    public static function countPending(): int
    {
        return (int) DB::run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "` WHERE `status` = ?",
            [self::STATUS_PENDING]
        )->fetchColumn();
    }

    /** Сменить статус комментария. */
    public static function setStatus(int $id, string $status): bool
    {
        if (!in_array($status, self::STATUSES, true)) {
            return false;
        }

        DB::run(
            "UPDATE `" . self::TABLE . "` SET `status` = ?, `updated_at` = NOW() WHERE `id` = ?",
            [$status, $id]
        );

        return true;
    }

    /** Удалить комментарий и его ответы. */
    public static function delete(int $id): void
    {
        DB::run("DELETE FROM `" . self::TABLE . "` WHERE `parent_id` = ?", [$id]);
        DB::run("DELETE FROM `" . self::TABLE . "` WHERE `id` = ?", [$id]);
    }

    /** Количество комментариев поста (одобренных). */
    public static function countApproved(int $postId): int
    {
        return (int) DB::run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "` WHERE `post_id` = ? AND `status` = ?",
            [$postId, self::STATUS_APPROVED]
        )->fetchColumn();
    }
}