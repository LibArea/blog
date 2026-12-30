<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Чтения по пользователям: поиск, списки админки, счётчики, баны.
 */
final class UserQuery
{
    private const TABLE = 'users';

    private const COLUMNS = '`id`, `username`, `email`, `about`, `donate_url`, `password`, `role`, `is_active`, `notify_replies`, `notify_activity`, `show_author_page`, `avatar_id`, `email_verified_at`, `email_verify_hash`, `created_at`, `updated_at`, `last_login_at`, `last_login_ip`, `registered_via`, `deleted_at`, `totp_enabled`, `totp_secret`, `totp_recovery`, `totp_last_step`';

    public function __construct(private readonly Database $db)
    {
    }

    /** Найти активного пользователя по email.
     * @return array<string, mixed>|null */
    public function findByEmail(string $email): ?array
    {
        $row = $this->db->run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "`
             WHERE `email` = ? AND `deleted_at` IS NULL LIMIT 1",
            [$email]
        )->fetch();

        return $row === false ? null : $row;
    }

    /** Найти пользователя по id.
     * @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        $row = $this->db->run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "`
             WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1",
            [$id]
        )->fetch();

        return $row === false ? null : $row;
    }

    /** Найти активного пользователя по нику.
     * @return array<string, mixed>|null */
    public function findByUsername(string $username): ?array
    {
        $row = $this->db->run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "`
             WHERE `username` = ? AND `deleted_at` IS NULL LIMIT 1",
            [$username]
        )->fetch();

        return $row === false ? null : $row;
    }

    /** Занят ли username (активным пользователем). */
    public function usernameExists(string $username): bool
    {
        return $this->db->run(
            "SELECT 1 FROM `" . self::TABLE . "` WHERE `username` = ? AND `deleted_at` IS NULL LIMIT 1",
            [$username]
        )->fetchColumn() !== false;
    }

    /** Сколько пользователей с данной ролью. */
    public function countByRole(string $role): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "` WHERE `role` = ?",
            [$role]
        )->fetchColumn();
    }

    /**
     * Активные пользователи указанных ролей — для ролевых уведомлений.
     *
     * @param array<int, string> $roles
     * @return array<int, int>
     */
    public function idsByRole(array $roles): array
    {
        $roles = array_values(array_filter($roles));
        if ($roles === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($roles), '?'));
        $rows = $this->db->run(
            "SELECT `id` FROM `" . self::TABLE . "`
             WHERE `role` IN ($placeholders) AND `deleted_at` IS NULL AND `is_active` = 1",
            $roles
        )->fetchAll();

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /** Путь к аватару пользователя (или null). */
    public function avatarPath(int $userId): ?string
    {
        $row = $this->db->run(
            "SELECT m.`path` FROM `" . self::TABLE . "` u JOIN `media` m ON m.`id` = u.`avatar_id` WHERE u.`id` = ? LIMIT 1",
            [$userId]
        )->fetch();

        if (!is_array($row) || empty($row['path'])) {
            return null;
        }

        return (string) $row['path'];
    }

    /**
     * Пути к аватарам пользователей — одна выборка на список.
     *
     * @param array<int, int> $userIds
     * @return array<int, string> id => путь (только пользователи с аватаром)
     */
    public function avatarPathsForIds(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->run(
            "SELECT u.`id`, m.`path` FROM `" . self::TABLE . "` u
             JOIN `media` m ON m.`id` = u.`avatar_id`
             WHERE u.`id` IN ($placeholders)",
            $ids
        )->fetchAll();

        $result = [];
        foreach ((array) $rows as $row) {
            $path = trim((string) ($row['path'] ?? ''));
            if ($path !== '') {
                $result[(int) $row['id']] = $path;
            }
        }

        return $result;
    }

    /** Путь к аватару владельца сайта — первого активного администратора (или null). */
    public function ownerAvatarPath(): ?string
    {
        $row = $this->db->run(
            "SELECT id FROM " . self::TABLE . "
             WHERE role = 'admin' AND deleted_at IS NULL AND is_active = 1
             ORDER BY id ASC LIMIT 1"
        )->fetch();

        if (!is_array($row) || empty($row['id'])) {
            return null;
        }

        return $this->avatarPath((int) $row['id']);
    }

    /** Занят ли email другим пользователем. */
    public function emailExists(string $email, ?int $excludeId = null): bool
    {
        $row = $excludeId !== null
            ? $this->db->run("SELECT `id` FROM `" . self::TABLE . "` WHERE `email` = ? AND `id` <> ? LIMIT 1", [$email, $excludeId])->fetch()
            : $this->db->run("SELECT `id` FROM `" . self::TABLE . "` WHERE `email` = ? LIMIT 1", [$email])->fetch();

        return is_array($row) && $row !== [];
    }

    /** Забанен ли пользователь (есть действующая запись в user_bans). */
    public function isBanned(int $userId): bool
    {
        $row = $this->db->run(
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
     * Список пользователей для админки вместе с общим числом под фильтром.
     *
     * total берётся из того же результата (COUNT(*) OVER ()). Счётчики постов
     * и «одна и та же сессия» считаются отдельными запросами только для
     * пользователей текущей страницы — агрегаты по всей таблице на каждый
     * показ списка были заметно дороже.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public function forAdminPage(string $search = '', int $limit = 30, int $offset = 0): array
    {
        [$where, $params] = self::searchClause($search);

        $rows = $this->db->run(
            "SELECT u.`id`, u.`username`, u.`email`, u.`role`, u.`is_active`,
                    u.`created_at`, u.`last_login_at`, u.`last_login_ip`,
                    u.`registered_via`,
                    lb.`reason` AS `ban_reason`,
                    lb.`expires_at` AS `ban_expires_at`,
                    CASE WHEN lb.`id` IS NOT NULL THEN 1 ELSE 0 END AS `ban_active`,
                    COUNT(*) OVER () AS `total`
             FROM `" . self::TABLE . "` u
             LEFT JOIN (
                 SELECT b1.`id`, b1.`user_id`, b1.`banned_by`, b1.`reason`,
                        b1.`created_at`, b1.`expires_at`, b1.`unbanned_at`, b1.`unbanned_by`
                 FROM `user_bans` b1
                 JOIN (
                     SELECT `user_id`, MAX(`id`) AS `mid`
                     FROM `user_bans`
                     WHERE `unbanned_at` IS NULL
                       AND (`expires_at` IS NULL OR `expires_at` > NOW())
                     GROUP BY `user_id`
                 ) b2 ON b2.`user_id` = b1.`user_id` AND b2.`mid` = b1.`id`
             ) lb ON lb.`user_id` = u.`id`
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

        if ($users === []) {
            // Пустая страница за пределами выдачи: COUNT(*) OVER () вернуть нечего.
            if ($offset > 0) {
                $total = (int) $this->db->run("SELECT COUNT(*) FROM `" . self::TABLE . "` u $where", $params)->fetchColumn();
            }

            return [[], $total];
        }

        return [$this->withActivityCounters($users), $total];
    }

    /**
     * Пользователи для поля «Соавторы»: первая страница списка и все уже
     * выбранные соавторы, даже если они не попали в лимит.
     *
     * @param array<int, int|string> $includeIds
     * @return list<array{id:int, username:string, role:string}>
     */
    public function forCoauthorPicker(array $includeIds = [], int $limit = 500): array
    {
        $limit = max(1, min(1000, $limit));
        $rows = $this->db->run(
            "SELECT `id`, `username`, `role` FROM `" . self::TABLE . "`
             WHERE `deleted_at` IS NULL
             ORDER BY `id` ASC
             LIMIT ?",
            [$limit]
        )->fetchAll();

        $users = $this->pickerUsers((array) $rows);
        $known = array_column($users, 'id');
        $missing = [];
        foreach ($includeIds as $value) {
            $id = (int) $value;
            if ($id > 0 && !in_array($id, $known, true) && !in_array($id, $missing, true)) {
                $missing[] = $id;
            }
        }

        if ($missing === []) {
            return $users;
        }

        $placeholders = implode(',', array_fill(0, count($missing), '?'));
        $extra = $this->db->run(
            "SELECT `id`, `username`, `role` FROM `" . self::TABLE . "`
             WHERE `deleted_at` IS NULL AND `id` IN ($placeholders)
             ORDER BY `id` ASC",
            $missing
        )->fetchAll();

        return array_merge($users, $this->pickerUsers((array) $extra));
    }

    /**
     * Поиск пользователей для подсказок поля «Соавторы».
     *
     * @return list<array{id:int, username:string, role:string}>
     */
    public function suggestCoauthors(string $query, int $limit = 20): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $limit = max(1, min(50, $limit));
        $like = '%' . self::escapeLike($query) . '%';
        $rows = $this->db->run(
            "SELECT `id`, `username`, `role` FROM `" . self::TABLE . "`
             WHERE `deleted_at` IS NULL
               AND (`username` LIKE ? ESCAPE '\\\\' OR `email` LIKE ? ESCAPE '\\\\')
             ORDER BY `username` ASC
             LIMIT ?",
            [$like, $like, $limit]
        )->fetchAll();

        return $this->pickerUsers((array) $rows);
    }

    /**
     * @param array<int, mixed> $rows
     * @return list<array{id:int, username:string, role:string}>
     */
    private function pickerUsers(array $rows): array
    {
        $users = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $id = (int) ($row['id'] ?? 0);
            if ($id < 1) {
                continue;
            }

            $users[] = [
                'id' => $id,
                'username' => (string) ($row['username'] ?? ''),
                'role' => (string) ($row['role'] ?? 'user'),
            ];
        }

        return $users;
    }

    /**
     * Досчитывает посты и число аккаунтов с того же IP — только для показанных
     * пользователей.
     *
     * @param array<int, array<string, mixed>> $users
     * @return array<int, array<string, mixed>>
     */
    private function withActivityCounters(array $users): array
    {
        $ids = array_map(static fn (array $u): int => (int) $u['id'], $users);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $postRows = $this->db->run(
            "SELECT `author_id`, COUNT(*) AS `cnt`
             FROM `entries`
             WHERE `deleted_at` IS NULL AND `author_id` IN ($placeholders)
             GROUP BY `author_id`",
            $ids
        )->fetchAll();

        $postsByAuthor = [];
        foreach ((array) $postRows as $row) {
            $postsByAuthor[(int) $row['author_id']] = (int) $row['cnt'];
        }

        $ips = [];
        foreach ($users as $user) {
            $ip = (string) ($user['last_login_ip'] ?? '');
            if ($ip !== '') {
                $ips[$ip] = $ip;
            }
        }

        $usersByIp = [];
        if ($ips !== []) {
            $ipPlaceholders = implode(',', array_fill(0, count($ips), '?'));
            $ipRows = $this->db->run(
                "SELECT `last_login_ip`, COUNT(*) AS `cnt`
                 FROM `" . self::TABLE . "`
                 WHERE `deleted_at` IS NULL AND `last_login_ip` IN ($ipPlaceholders)
                 GROUP BY `last_login_ip`",
                array_values($ips)
            )->fetchAll();

            foreach ((array) $ipRows as $row) {
                $usersByIp[(string) $row['last_login_ip']] = (int) $row['cnt'];
            }
        }

        foreach ($users as $index => $user) {
            $users[$index]['posts_count'] = $postsByAuthor[(int) $user['id']] ?? 0;
            $users[$index]['ip_user_count'] = $usersByIp[(string) ($user['last_login_ip'] ?? '')] ?? 0;
        }

        return $users;
    }

    /** Сколько пользователей забанено сейчас (для бейджа в меню). */
    public function countBanned(): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(DISTINCT `user_id`) FROM `user_bans`
             WHERE `unbanned_at` IS NULL AND (`expires_at` IS NULL OR `expires_at` > NOW())"
        )->fetchColumn();
    }

    /** Сколько администраторов (защита от снятия последнего). */
    public function countAdmins(): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "`
             WHERE `role` = 'admin' AND `deleted_at` IS NULL AND `is_active` = 1"
        )->fetchColumn();
    }

    /**
     * Сводка для дашборда: всего и активных пользователей.
     *
     * @return array{total:int,active:int}
     */
    public function summary(): array
    {
        $row = $this->db->run(
            "SELECT COUNT(*) AS `total`, COALESCE(SUM(`is_active` = 1), 0) AS `active`
             FROM `" . self::TABLE . "`
             WHERE `deleted_at` IS NULL"
        )->fetch();

        return [
            'total' => (int) ($row['total'] ?? 0),
            'active' => (int) ($row['active'] ?? 0),
        ];
    }

    /**
     * Все не удалённые пользователи (id, username, email) — для прелоада импорта.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allActiveForImport(): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run(
            "SELECT `id`, `username`, `email` FROM `" . self::TABLE . "` WHERE `deleted_at` IS NULL"
        )->fetchAll();

        return $rows;
    }

    /** Сколько демо-пользователей (email на @example.com). */
    public function countDemo(): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "` WHERE `deleted_at` IS NULL AND `email` LIKE '%@example.com'"
        )->fetchColumn();
    }

    /** id первого администратора (или 0, если такого нет). */
    public function firstAdminId(): int
    {
        $row = $this->db->run(
            "SELECT `id` FROM `" . self::TABLE . "`
             WHERE `role` = 'admin' AND `deleted_at` IS NULL
             ORDER BY `id` ASC LIMIT 1"
        )->fetch();

        return is_array($row) && $row !== [] ? (int) $row['id'] : 0;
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
