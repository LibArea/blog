<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Пользователи блога: создание, роли, баны, пароль.
 *
 * Выборки — UserQuery.
 */
final class User
{
    private const TABLE = 'users';

    /** Допустимые роли. */
    public const ROLES = ['user', 'moderator', 'editor', 'admin'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Проверить пароль хеша пользователя.
     *
     * @param array<string, mixed> $user
     */
    public function verifyPassword(array $user, string $password): bool
    {
        return is_string($user['password'] ?? null)
            && $user['password'] !== ''
            && password_verify($password, $user['password']);
    }

    /**
     * Обновить хеш пароля, если алгоритм или стоимость устарели.
     *
     * @param array<string, mixed> $user
     */
    public function rehashPasswordIfNeeded(array $user, string $password): bool
    {
        $hash = (string) ($user['password'] ?? '');

        if ($hash === '' || !password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            return false;
        }

        $this->db->run(
            'UPDATE `' . self::TABLE . '` SET `password` = ? WHERE `id` = ?',
            [password_hash($password, PASSWORD_DEFAULT), (int) ($user['id'] ?? 0)]
        );

        return true;
    }

    /**
     * Холостая проверка пароля для несуществующего пользователя.
     *
     * Вызывается, когда email не найден: время ответа не должно выдавать,
     * зарегистрирован адрес или нет.
     */
    public function fakePasswordCheck(string $password): void
    {
        password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
    }

    /**
     * Признак «активный» (поле is_active + не удалён).
     *
     * @param array<string, mixed> $user
     */
    public function isActive(array $user): bool
    {
        return (int) ($user['is_active'] ?? 0) === 1 && empty($user['deleted_at']);
    }

    /**
     * Роль пользователя (admin/moderator/user).
     *
     * @param array<string, mixed> $user
     */
    public function role(array $user): string
    {
        return (string) ($user['role'] ?? 'user');
    }

    /** @param array<string, mixed> $user */
    public function isAdmin(array $user): bool
    {
        return $this->role($user) === 'admin';
    }

    /** @param array<string, mixed> $user */
    public function isModerator(array $user): bool
    {
        return in_array($this->role($user), ['moderator', 'admin'], true);
    }

    /** Включена ли 2FA у пользователя.
     *
     * @param array<string, mixed> $user
     */
    public function totpEnabled(array $user): bool
    {
        return (int) ($user['totp_enabled'] ?? 0) === 1
            && !empty($user['totp_secret']);
    }

    /** Текущий секрет TOTP (расшифрованный) или null.
     *
     * @param array<string, mixed> $user
     */
    public function totpSecret(array $user): ?string
    {
        $stored = $user['totp_secret'] ?? '';
        if ($stored === '') {
            return null;
        }

        $secret = \App\Services\Security\Totp::decrypt((string) $stored);

        return $secret !== '' ? $secret : null;
    }

    /** Сохранить включение 2FA: секрет + recovery-хеши.
     *
     * @param array<int, string> $recoveryHashes
     */
    public function enableTotp(int $id, string $secret, array $recoveryHashes): void
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "`
             SET `totp_enabled` = 1, `totp_secret` = ?, `totp_recovery` = ?, `totp_last_step` = 0, `updated_at` = NOW()
             WHERE `id` = ?",
            [
                \App\Services\Security\Totp::encrypt($secret),
                (string) json_encode($recoveryHashes, JSON_UNESCAPED_UNICODE),
                $id,
            ]
        );
    }

    /** Отключить 2FA. */
    public function disableTotp(int $id): void
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "`
             SET `totp_enabled` = 0, `totp_secret` = NULL, `totp_recovery` = NULL, `totp_last_step` = 0, `updated_at` = NOW()
             WHERE `id` = ?",
            [$id]
        );
    }

    /** Хеши recovery-кодов пользователя (массив) или пустой массив.
     *
     * @param array<string, mixed> $user
     * @return array<int, string>
     */
    public function totpRecovery(array $user): array
    {
        $raw = (string) ($user['totp_recovery'] ?? '');
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** Заменить набор recovery-хешей.
     *
     * @param array<int, string> $hashes
     */
    public function setTotpRecovery(int $id, array $hashes): void
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "`
             SET `totp_recovery` = ?, `updated_at` = NOW() WHERE `id` = ?",
            [(string) json_encode($hashes, JSON_UNESCAPED_UNICODE), $id]
        );
    }

    /**
     * «Занять» шаг TOTP: успешно только если он ещё не использовался.
     *
     * Атомарный UPDATE закрывает гонку двух параллельных входов
     * с одним и тем же кодом.
     */
    public function consumeTotpStep(int $id, int $step): bool
    {
        $statement = $this->db->run(
            "UPDATE `" . self::TABLE . "`
             SET `totp_last_step` = ?, `updated_at` = NOW()
             WHERE `id` = ? AND `totp_last_step` < ?",
            [$step, $id, $step]
        );

        return $statement->rowCount() > 0;
    }

    /**
     * Все пользователи с полями экспорта, в исходном порядке.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allForExport(): array
    {
        $rows = $this->db->run(
            "SELECT `id`, `username`, `email`, `role`, `is_active`, `notify_replies`, `notify_activity`,
                    `show_author_page`, `avatar_id`, `created_at`, `last_login_at`, `registered_via`
             FROM `" . self::TABLE . "` ORDER BY `id` ASC"
        )->fetchAll();

        return $rows;
    }

    /**
     * Создать пользователя при импорте: пароль «пустышка» и даты из архива.
     * Возвращает id.
     *
     * @param array<string, mixed> $data
     */
    public function importCreate(array $data): int
    {
        $this->db->run(
            "INSERT INTO `" . self::TABLE . "`
             (`username`, `email`, `password`, `role`, `is_active`,
              `show_author_page`, `notify_replies`, `notify_activity`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())",
            [
                $data['username'],
                $data['email'],
                password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
                $data['role'] ?? 'user',
                (int) ($data['is_active'] ?? 1),
                (int) ($data['show_author_page'] ?? 1),
                (int) ($data['notify_replies'] ?? 1),
                (int) ($data['notify_activity'] ?? 1),
                $data['created_at'] ?? date('Y-m-d H:i:s'),
            ]
        );

        return $this->db->lastId();
    }

    /**
     * Создать пользователя, возвращает id.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $this->db->run(
            "INSERT INTO `" . self::TABLE . "`
             (`username`, `email`, `password`, `role`, `is_active`, `registered_via`, `email_verified_at`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, IF(? = 1, NOW(), NULL), NOW(), NOW())",
            [
                $data['username'],
                $data['email'],
                $data['password'],
                $data['role'] ?? 'user',
                isset($data['is_active']) ? (int) $data['is_active'] : 0,
                $data['registered_via'] ?? null,
                !empty($data['email_verified']) ? 1 : 0,
            ]
        );

        return $this->db->lastId();
    }

    /**
     * id пользователя, у которого файл является аватаром (или 0).
     */
    public function findByAvatarId(int $mediaId): int
    {
        if ($mediaId < 1) {
            return 0;
        }

        $row = $this->db->run(
            "SELECT `id` FROM `" . self::TABLE . "` WHERE `avatar_id` = ? LIMIT 1",
            [$mediaId]
        )->fetch();

        return is_array($row) && $row !== [] ? (int) $row['id'] : 0;
    }

    /**
     * Подтверждён ли email.
     *
     * Администратору подтверждение не нужно: он сам ставит сайт и не может
     * прислать себе письмо. Для остальных аккаунтов смотрится отметка.
     *
     * @param array<string, mixed> $user
     */
    public function isEmailVerified(array $user): bool
    {
        if (($user['role'] ?? '') === 'admin') {
            return true;
        }

        return !empty($user['email_verified_at']);
    }

    /** Сбросить подтверждение email (например, при смене адреса). */
    public function resetEmailVerification(int $id): void
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `email_verified_at` = NULL, `email_verify_hash` = NULL, `updated_at` = NOW() WHERE `id` = ?",
            [$id]
        );
    }

    /** Выдать токен подтверждения email, возвращает токен для ссылки. */
    public function issueEmailVerification(int $id): string
    {
        $token = bin2hex(random_bytes(24));

        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `email_verify_hash` = ?, `updated_at` = NOW() WHERE `id` = ?",
            [hash('sha256', $token), $id]
        );

        return $token;
    }

    /** Проверить токен и отметить email подтверждённым. */
    public function verifyEmailToken(int $id, string $token): bool
    {
        $row = $this->db->run(
            "SELECT `email_verify_hash` FROM `" . self::TABLE . "` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1",
            [$id]
        )->fetch();

        if (!is_array($row) || empty($row['email_verify_hash'])) {
            return false;
        }

        if (!hash_equals((string) $row['email_verify_hash'], hash('sha256', $token))) {
            return false;
        }

        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `email_verified_at` = NOW(), `email_verify_hash` = NULL, `updated_at` = NOW() WHERE `id` = ?",
            [$id]
        );

        return true;
    }

    /** Привязать аватар (id медиафайла) или снять его. */
    public function setAvatar(int $id, ?int $mediaId): void
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `avatar_id` = ?, `updated_at` = NOW() WHERE `id` = ?",
            [$mediaId, $id]
        );
    }

    /** Включить/выключить письма об ответах на комментарии. */
    public function setNotifyReplies(int $id, bool $enabled): void
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `notify_replies` = ?, `updated_at` = NOW() WHERE `id` = ?",
            [$enabled ? 1 : 0, $id]
        );
    }

    /**
     * Уведомления на сайте о своих статьях (комментарии, упоминания).
     *
     * @param array<string, mixed> $user
     */
    public function notifyActivity(array $user): bool
    {
        return (int) ($user['notify_activity'] ?? 1) === 1;
    }

    public function setNotifyActivity(int $id, bool $enabled): void
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `notify_activity` = ?, `updated_at` = NOW() WHERE `id` = ?",
            [$enabled ? 1 : 0, $id]
        );
    }

    /** Текст «О себе» пользователя.
     *
     * @param array<string, mixed> $user
     */
    public function about(array $user): string
    {
        $value = trim((string) ($user['about'] ?? ''));

        return $value === '' ? '' : (string) html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public function setAbout(int $id, string $about): void
    {
        $about = trim($about);
        $about = html_entity_decode($about, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `about` = ?, `updated_at` = NOW() WHERE `id` = ?",
            [$about !== '' ? $about : null, $id]
        );
    }

    /** Внешняя ссылка для донатов из профиля автора.
     *
     * @param array<string, mixed> $user
     */
    public function donateUrl(array $user): string
    {
        return trim((string) ($user['donate_url'] ?? ''));
    }

    /** Задать внешнюю ссылку для донатов; пустая строка очищает поле. */
    public function setDonateUrl(int $id, ?string $url): void
    {
        $url = $url !== null ? trim($url) : '';
        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `donate_url` = ?, `updated_at` = NOW() WHERE `id` = ?",
            [$url !== '' ? $url : null, $id]
        );
    }

    /** Показывает ли пользователь свою публичную страницу автора.
     *
     * @param array<string, mixed> $user
     */
    public function showAuthorPage(array $user): bool
    {
        return (int) ($user['show_author_page'] ?? 1) === 1;
    }

    /** Задать видимость публичной страницы автора. */
    public function setShowAuthorPage(int $id, bool $show): void
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `show_author_page` = ?, `updated_at` = NOW() WHERE `id` = ?",
            [$show ? 1 : 0, $id]
        );
    }

    /** Отметить успешный вход. */
    public function touchLogin(int $id, ?string $ip = null): void
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `last_login_at` = NOW(), `last_login_ip` = ? WHERE `id` = ?",
            [$ip, $id]
        );
    }

    /** Обновить имя и email пользователя. */
    public function updateProfile(int $id, string $username, string $email): void
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `username` = ?, `email` = ?, `updated_at` = NOW() WHERE `id` = ?",
            [mb_substr($username, 0, 100), mb_substr($email, 0, 150), $id]
        );
    }

    /** Сменить роль. */
    public function setRole(int $id, string $role): bool
    {
        if (!\App\Services\Security\RoleRegistry::exists($role)) {
            return false;
        }

        $this->db->run("UPDATE `" . self::TABLE . "` SET `role` = ?, `updated_at` = NOW() WHERE `id` = ?", [$role, $id]);

        return true;
    }

    /** Активировать/деактивировать аккаунт. */
    public function setActive(int $id, bool $active): void
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `is_active` = ?, `updated_at` = NOW() WHERE `id` = ?",
            [$active ? 1 : 0, $id]
        );
    }

    /** Забанить: закрывает прежние активные баны и создаёт новый. */
    public function ban(int $id, ?string $reason, ?string $until, int $bannedBy): void
    {
        $this->db->run(
            "UPDATE `user_bans` SET `unbanned_at` = NOW(), `unbanned_by` = ?
             WHERE `user_id` = ? AND `unbanned_at` IS NULL",
            [$bannedBy, $id]
        );

        $this->db->run(
            "INSERT INTO `user_bans` (`user_id`, `banned_by`, `reason`, `created_at`, `expires_at`)
             VALUES (?, ?, ?, NOW(), ?)",
            [$id, $bannedBy, $reason !== null ? mb_substr($reason, 0, 500) : null, $until]
        );
    }

    /** Разбанить. */
    public function unban(int $id, int $by): void
    {
        $this->db->run(
            "UPDATE `user_bans` SET `unbanned_at` = NOW(), `unbanned_by` = ?
             WHERE `user_id` = ? AND `unbanned_at` IS NULL",
            [$by, $id]
        );
    }

    /** Мягкое удаление: скрыть аккаунт и закрыть баны. */
    public function delete(int $id, ?int $by = null): void
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "`
             SET `deleted_at` = NOW(), `is_active` = 0, `avatar_id` = NULL, `updated_at` = NOW() WHERE `id` = ?",
            [$id]
        );
        $this->db->run(
            "UPDATE `user_bans` SET `unbanned_at` = NOW(), `unbanned_by` = ?
             WHERE `user_id` = ? AND `unbanned_at` IS NULL",
            [$by, $id]
        );
    }

    /**
     * Создать токен сброса пароля. Возвращает полный токен (selector + verifier) или null,
     * если пользователя с таким email нет.
     */
    public function createPasswordReset(string $email): ?string
    {
        $user = (new UserQuery($this->db))->findByEmail($email);
        if ($user === null) {
            return null;
        }

        $this->db->run('DELETE FROM `password_resets` WHERE `email` = ?', [$email]);

        $selector = bin2hex(random_bytes(9));
        $verifier = bin2hex(random_bytes(20));

        $this->db->run(
            'INSERT INTO `password_resets` (`email`, `selector`, `token_hash`, `created_at`) VALUES (?, ?, ?, NOW())',
            [$email, $selector, hash('sha256', $verifier)]
        );

        return $selector . $verifier;
    }

    /**
     * Проверить токен сброса (не старше 60 минут). Возвращает email или null.
     */
    public function checkPasswordReset(string $token): ?string
    {
        $token = trim($token);
        if (strlen($token) <= 18) {
            return null;
        }

        $selector = substr($token, 0, 18);
        $verifier = substr($token, 18);

        $row = $this->db->run(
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
    public function clearPasswordResets(string $email): void
    {
        $this->db->run('DELETE FROM `password_resets` WHERE `email` = ?', [$email]);
    }

    /** Установить новый пароль. */
    public function setPassword(int $id, string $password): void
    {
        $this->db->run(
            'UPDATE `' . self::TABLE . '` SET `password` = ?, `updated_at` = NOW() WHERE `id` = ?',
            [password_hash($password, PASSWORD_DEFAULT), $id]
        );
    }
}
