<?php

declare(strict_types=1);

namespace App\Models;

use Hleb\Base\Model;
use Hleb\Static\DB;

/**
 * Пользователи блога.
 */
final class User extends Model
{
    private const TABLE = 'users';

    /** Допустимые роли. */
    public const ROLES = ['user', 'moderator', 'admin'];

    /** Найти активного пользователя по email. */
    public static function findByEmail(string $email): ?array
    {
        $row = DB::run(
            "SELECT * FROM `" . self::TABLE . "`
             WHERE `email` = ? AND `deleted_at` IS NULL LIMIT 1",
            [$email]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /** Найти пользователя по id. */
    public static function findById(int $id): ?array
    {
        $row = DB::run(
            "SELECT * FROM `" . self::TABLE . "`
             WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1",
            [$id]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /** Проверить пароль хеша пользователя. */
    public static function verifyPassword(array $user, string $password): bool
    {
        return is_string($user['password'] ?? null)
            && $user['password'] !== ''
            && password_verify($password, $user['password']);
    }

    /** Признак «активный» (поле is_active + не удалён). */
    public static function isActive(array $user): bool
    {
        return (int) ($user['is_active'] ?? 0) === 1 && empty($user['deleted_at']);
    }

    /** Роль пользователя (admin/moderator/user). */
    public static function role(array $user): string
    {
        return (string) ($user['role'] ?? 'user');
    }

    public static function isAdmin(array $user): bool
    {
        return self::role($user) === 'admin';
    }

    public static function isModerator(array $user): bool
    {
        return in_array(self::role($user), ['moderator', 'admin'], true);
    }

    /** Забанен ли пользователь (есть действующая запись в user_bans). */
    public static function isBanned(int $userId): bool
    {
        $row = DB::run(
            "SELECT `id` FROM `user_bans`
             WHERE `user_id` = ?
               AND `unbanned_at` IS NULL
               AND (`expires_at` IS NULL OR `expires_at` > NOW())
             LIMIT 1",
            [$userId]
        )->fetch();

        return is_array($row) && $row !== [];
    }

    /** Создать пользователя, возвращает id. */
    public static function create(array $data): int
    {
        DB::run(
            "INSERT INTO `" . self::TABLE . "`
             (`username`, `email`, `password`, `role`, `is_active`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, NOW(), NOW())",
            [
                $data['username'],
                $data['email'],
                $data['password'],
                $data['role'] ?? 'user',
                isset($data['is_active']) ? (int) $data['is_active'] : 0,
            ]
        );

        return (int) DB::run("SELECT LAST_INSERT_ID() AS `id`")->fetch()['id'];
    }

    /** Отметить успешный вход. */
    public static function touchLogin(int $id, ?string $ip = null): void
    {
        DB::run(
            "UPDATE `" . self::TABLE . "` SET `last_login_at` = NOW(), `last_login_ip` = ? WHERE `id` = ?",
            [$ip, $id]
        );
    }

    /** Список пользователей для админки (с действующим баном и последним входом). */
    public static function forAdmin(string $search = '', int $limit = 30, int $offset = 0): array
    {
        [$where, $params] = self::searchClause($search);

        $rows = DB::run(
            "SELECT u.`id`, u.`username`, u.`email`, u.`role`, u.`is_active`,
                    u.`created_at`, u.`last_login_at`, u.`last_login_ip`,
                    u.`registered_via`,
                    lb.`reason` AS `ban_reason`,
                    lb.`expires_at` AS `ban_expires_at`,
                    CASE WHEN lb.`id` IS NOT NULL THEN 1 ELSE 0 END AS `ban_active`,
                    COALESCE(pc.`cnt`, 0) AS `posts_count`,
                    COALESCE(ipc.`cnt`, 0) AS `ip_user_count`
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

        return is_array($rows) ? $rows : [];
    }

    /** Сколько всего пользователей под фильтром. */
    public static function countForAdmin(string $search = ''): int
    {
        [$where, $params] = self::searchClause($search);

        return (int) DB::run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "` u $where",
            $params
        )->fetchColumn();
    }

    /** Сколько пользователей забанено сейчас (для бейджа в меню). */
    public static function countBanned(): int
    {
        return (int) DB::run(
            "SELECT COUNT(DISTINCT `user_id`) FROM `user_bans`
             WHERE `unbanned_at` IS NULL AND (`expires_at` IS NULL OR `expires_at` > NOW())"
        )->fetchColumn();
    }

    /** Сколько администраторов (защита от снятия последнего). */
    public static function countAdmins(): int
    {
        return (int) DB::run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "`
             WHERE `role` = 'admin' AND `deleted_at` IS NULL AND `is_active` = 1"
        )->fetchColumn();
    }

    /** Сменить роль. */
    public static function setRole(int $id, string $role): bool
    {
        if (!in_array($role, self::ROLES, true)) {
            return false;
        }

        DB::run("UPDATE `" . self::TABLE . "` SET `role` = ?, `updated_at` = NOW() WHERE `id` = ?", [$role, $id]);

        return true;
    }

    /** Активировать/деактивировать аккаунт. */
    public static function setActive(int $id, bool $active): void
    {
        DB::run(
            "UPDATE `" . self::TABLE . "` SET `is_active` = ?, `updated_at` = NOW() WHERE `id` = ?",
            [$active ? 1 : 0, $id]
        );
    }

    /** Забанить: закрывает прежние активные баны и создаёт новый. */
    public static function ban(int $id, ?string $reason, ?string $until, int $bannedBy): void
    {
        DB::run(
            "UPDATE `user_bans` SET `unbanned_at` = NOW(), `unbanned_by` = ?
             WHERE `user_id` = ? AND `unbanned_at` IS NULL",
            [$bannedBy, $id]
        );

        DB::run(
            "INSERT INTO `user_bans` (`user_id`, `banned_by`, `reason`, `created_at`, `expires_at`)
             VALUES (?, ?, ?, NOW(), ?)",
            [$id, $bannedBy, $reason !== null ? mb_substr($reason, 0, 500) : null, $until]
        );
    }

    /** Разбанить. */
    public static function unban(int $id, int $by): void
    {
        DB::run(
            "UPDATE `user_bans` SET `unbanned_at` = NOW(), `unbanned_by` = ?
             WHERE `user_id` = ? AND `unbanned_at` IS NULL",
            [$by, $id]
        );
    }

    /** Мягкое удаление: скрыть аккаунт и закрыть баны. */
    public static function delete(int $id, ?int $by = null): void
    {
        DB::run(
            "UPDATE `" . self::TABLE . "`
             SET `deleted_at` = NOW(), `is_active` = 0, `updated_at` = NOW() WHERE `id` = ?",
            [$id]
        );
        DB::run(
            "UPDATE `user_bans` SET `unbanned_at` = NOW(), `unbanned_by` = ?
             WHERE `user_id` = ? AND `unbanned_at` IS NULL",
            [$by, $id]
        );
    }

    /**
     * Создать токен сброса пароля. Возвращает полный токен (selector + verifier) или null,
     * если пользователя с таким email нет.
     */
    public static function createPasswordReset(string $email): ?string
    {
        $user = self::findByEmail($email);
        if ($user === null) {
            return null;
        }

        DB::run('DELETE FROM `password_resets` WHERE `email` = ?', [$email]);

        $selector = bin2hex(random_bytes(9));
        $verifier = bin2hex(random_bytes(20));

        DB::run(
            'INSERT INTO `password_resets` (`email`, `selector`, `token_hash`, `created_at`) VALUES (?, ?, ?, NOW())',
            [$email, $selector, hash('sha256', $verifier)]
        );

        return $selector . $verifier;
    }

    /**
     * Проверить токен сброса (не старше 60 минут). Возвращает email или null.
     */
    public static function checkPasswordReset(string $token): ?string
    {
        $token = trim($token);
        if (strlen($token) <= 18) {
            return null;
        }

        $selector = substr($token, 0, 18);
        $verifier = substr($token, 18);

        $row = DB::run(
            'SELECT `email`, `token_hash` FROM `password_resets`
             WHERE `selector` = ? AND `created_at` > DATE_SUB(NOW(), INTERVAL 60 MINUTE) LIMIT 1',
            [$selector]
        )->fetch();

        if (!is_array($row) || $row === []) {
            return null;
        }

        return hash_equals((string) $row['token_hash'], hash('sha256', $verifier))
            ? (string) $row['email']
            : null;
    }

    /** Погасить все токены сброса для email. */
    public static function clearPasswordResets(string $email): void
    {
        DB::run('DELETE FROM `password_resets` WHERE `email` = ?', [$email]);
    }

    /** Установить новый пароль. */
    public static function setPassword(int $id, string $password): void
    {
        DB::run(
            'UPDATE `' . self::TABLE . '` SET `password` = ?, `updated_at` = NOW() WHERE `id` = ?',
            [password_hash($password, PASSWORD_DEFAULT), $id]
        );
    }

    /** @return array{0:string,1:array} */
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