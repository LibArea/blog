<?php

declare(strict_types=1);

namespace App\Models;

use Hleb\Base\Model;

/**
 * Чтения по пользователям: поиск, списки админки, счётчики, баны.
 */
final class UserQuery extends Model
{
    private const TABLE = 'users';

    /** Найти активного пользователя по email.
     * @return array<string, mixed>|null */
    public static function findByEmail(string $email): ?array
    {
        $row = Db::run(
            "SELECT * FROM `" . self::TABLE . "`
             WHERE `email` = ? AND `deleted_at` IS NULL LIMIT 1",
            [$email]
        )->fetch();

        return $row === false ? null : $row;
    }

    /** Найти пользователя по id.
     * @return array<string, mixed>|null */
    public static function findById(int $id): ?array
    {
        $row = Db::run(
            "SELECT * FROM `" . self::TABLE . "`
             WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1",
            [$id]
        )->fetch();

        return $row === false ? null : $row;
    }

    /** Найти активного пользователя по нику.
     * @return array<string, mixed>|null */
    public static function findByUsername(string $username): ?array
    {
        $row = Db::run(
            "SELECT * FROM `" . self::TABLE . "`
             WHERE `username` = ? AND `deleted_at` IS NULL LIMIT 1",
            [$username]
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Активные пользователи указанных ролей — для ролевых уведомлений.
     *
     * @param array<int, string> $roles
     * @return array<int, int>
     */
    public static function idsByRole(array $roles): array
    {
        $roles = array_values(array_filter($roles));
        if ($roles === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($roles), '?'));
        $rows = Db::run(
            "SELECT `id` FROM `" . self::TABLE . "`
             WHERE `role` IN ($placeholders) AND `deleted_at` IS NULL AND `is_active` = 1",
            $roles
        )->fetchAll();

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /** Путь к аватару пользователя (или null). */    public static function avatarPath(int $userId): ?string
    {
        $row = Db::run(
            "SELECT m.`path` FROM `" . self::TABLE . "` u JOIN `media` m ON m.`id` = u.`avatar_id` WHERE u.`id` = ? LIMIT 1",
            [$userId]
        )->fetch();

        if (!is_array($row) || empty($row['path'])) {
            return null;
        }

        return (string) $row['path'];
    }

    /** Занят ли email другим пользователем. */
    public static function emailExists(string $email, ?int $excludeId = null): bool
    {
        $row = $excludeId !== null
            ? Db::run("SELECT `id` FROM `" . self::TABLE . "` WHERE `email` = ? AND `id` <> ? LIMIT 1", [$email, $excludeId])->fetch()
            : Db::run("SELECT `id` FROM `" . self::TABLE . "` WHERE `email` = ? LIMIT 1", [$email])->fetch();

        return is_array($row) && $row !== [];
    }

    /** Забанен ли пользователь (есть действующая запись в user_bans). */
    public static function isBanned(int $userId): bool
    {
        $row = Db::run(
            "SELECT `id` FROM `user_bans`
             WHERE `user_id` = ?
               AND `unbanned_at` IS NULL
               AND (`expires_at` IS NULL OR `expires_at` > NOW())
             LIMIT 1",
            [$userId]
        )->fetch();

        return is_array($row) && $row !== [];
    }

    /**
     * Список пользователей для админки вместе с общим числом под фильтром —
     * одним запросом. total берётся из того же результата (COUNT(*) OVER ()),
     * поэтому список и счётчик не могут разойтись.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public static function forAdminPage(string $search = '', int $limit = 30, int $offset = 0): array
    {
        [$where, $params] = self::searchClause($search);

        $rows = Db::run(
            "SELECT u.`id`, u.`username`, u.`email`, u.`role`, u.`is_active`,
                    u.`created_at`, u.`last_login_at`, u.`last_login_ip`,
                    u.`registered_via`,
                    lb.`reason` AS `ban_reason`,
                    lb.`expires_at` AS `ban_expires_at`,
                    CASE WHEN lb.`id` IS NOT NULL THEN 1 ELSE 0 END AS `ban_active`,
                    COALESCE(pc.`cnt`, 0) AS `posts_count`,
                    COALESCE(ipc.`cnt`, 0) AS `ip_user_count`,
                    COUNT(*) OVER () AS `total`
             FROM `" . self::TABLE . "` u
             LEFT JOIN (
                 SELECT b1.*
                 FROM `user_bans` b1
                 JOIN (
                     SELECT `user_id`, MAX(`id`) AS `mid`
                     FROM `user_bans`
                     WHERE `unbanned_at` IS NULL
                       AND (`expires_at` IS NULL OR `expires_at` > NOW())
                     GROUP BY `user_id`
                 ) b2 ON b2.`user_id` = b1.`user_id` AND b2.`mid` = b1.`id`
             ) lb ON lb.`user_id` = u.`id`
             LEFT JOIN (
                 SELECT `author_id`, COUNT(*) AS `cnt`
                 FROM `posts`
                 WHERE `deleted_at` IS NULL
                 GROUP BY `author_id`
             ) pc ON pc.`author_id` = u.`id`
             LEFT JOIN (
                 SELECT `last_login_ip`, COUNT(*) AS `cnt`
                 FROM `" . self::TABLE . "`
                 WHERE `last_login_ip` IS NOT NULL AND `last_login_ip` <> '' AND `deleted_at` IS NULL
                 GROUP BY `last_login_ip`
             ) ipc ON ipc.`last_login_ip` = u.`last_login_ip`
             $where
             ORDER BY u.`id` ASC
             LIMIT ? OFFSET ?",
            array_merge($params, [$limit, $offset])
        )->fetchAll();

        $total = 0;
        $users = [];
        foreach ((array) $rows as $row) {
            if ($total === 0) {
                $total = (int) ($row['total'] ?? 0);
            }
            unset($row['total']);
            $users[] = $row;
        }

        return [$users, $total];
    }

    /** Сколько пользователей забанено сейчас (для бейджа в меню). */
    public static function countBanned(): int
    {
        return (int) Db::run(
            "SELECT COUNT(DISTINCT `user_id`) FROM `user_bans`
             WHERE `unbanned_at` IS NULL AND (`expires_at` IS NULL OR `expires_at` > NOW())"
        )->fetchColumn();
    }

    /** Сколько администраторов (защита от снятия последнего). */
    public static function countAdmins(): int
    {
        return (int) Db::run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "`
             WHERE `role` = 'admin' AND `deleted_at` IS NULL AND `is_active` = 1"
        )->fetchColumn();
    }

    /** @return array{0:string,1:array<int, string>} */
    private static function searchClause(string $search): array
    {
        $where = "WHERE u.`deleted_at` IS NULL";
        $params = [];

        $search = trim($search);
        if ($search !== '') {
            // Точное совпадение IP показываем как «с одним IP» (для кнопки «по IP»):
            // здесь достаточно выбрать пользователей с равным last_login_ip.
            if (filter_var($search, FILTER_VALIDATE_IP) !== false) {
                $where .= " AND u.`last_login_ip` = ?";
                $params = [$search];
            } else {
                $like = '%' . self::escapeLike($search) . '%';
                $where .= " AND (u.`username` LIKE ? ESCAPE '\\\\' OR u.`email` LIKE ? ESCAPE '\\\\')";
                $params = [$like, $like];
            }
        }

        return [$where, $params];
    }

    /**
     * Экранирует спецсимволы LIKE (%, _ и сам \), чтобы запрос
     * «100%» искал дословно, а не как любую строку.
     */
    private static function escapeLike(string $value): string
    {
        return addcslashes($value, "\\%_");
    }
}
