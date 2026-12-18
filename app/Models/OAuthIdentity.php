<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Привязки внешних аккаунтов (Яндекс ID, VK ID, провайдеры плагинов) к пользователю.
 */
final class OAuthIdentity
{
    private const TABLE = 'oauth_identities';

    private const COLUMNS = '`id`, `user_id`, `provider`, `provider_user_id`, `email`, `created_at`, `last_login_at`';

    /** @return array<string, mixed>|null */
    public static function findByProvider(string $provider, string $providerUserId): ?array
    {
        $row = Db::run(
            'SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` WHERE `provider` = ? AND `provider_user_id` = ? LIMIT 1',
            [$provider, $providerUserId]
        )->fetch();

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public static function findForUser(int $userId, string $provider): ?array
    {
        $row = Db::run(
            'SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` WHERE `user_id` = ? AND `provider` = ? LIMIT 1',
            [$userId, $provider]
        )->fetch();

        return is_array($row) ? $row : null;
    }

    /** @return array<int, array<string, mixed>> */
    public static function allForUser(int $userId): array
    {
        $rows = Db::run(
            'SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` WHERE `user_id` = ? ORDER BY `provider` ASC, `id` ASC',
            [$userId]
        )->fetchAll();

        return (array) $rows;
    }

    /**
     * Привязать внешний аккаунт к пользователю.
     *
     * Внешний аккаунт, уже занятый другим пользователем, не перепривязывается.
     * Прежняя привязка этого же пользователя к другому аккаунту провайдера заменяется.
     */
    public static function link(int $userId, string $provider, string $providerUserId, ?string $email): bool
    {
        if ($userId < 1 || $provider === '' || $providerUserId === '') {
            return false;
        }

        try {
            return (bool) Db::transaction(static function () use ($userId, $provider, $providerUserId, $email): bool {
                $existing = self::findByProvider($provider, $providerUserId);
                if ($existing !== null) {
                    if ((int) $existing['user_id'] !== $userId) {
                        return false;
                    }

                    Db::run(
                        'UPDATE `' . self::TABLE . '` SET `email` = ? WHERE `id` = ?',
                        [$email, (int) $existing['id']]
                    );

                    return true;
                }

                $own = self::findForUser($userId, $provider);
                if ($own !== null) {
                    Db::run('DELETE FROM `' . self::TABLE . '` WHERE `id` = ?', [(int) $own['id']]);
                }

                Db::run(
                    'INSERT INTO `' . self::TABLE . '` (`user_id`, `provider`, `provider_user_id`, `email`, `created_at`)
                     VALUES (?, ?, ?, ?, NOW())',
                    [$userId, $provider, $providerUserId, $email]
                );

                return true;
            });
        } catch (\Throwable) {
            return false;
        }
    }

    public static function touchLogin(int $id): void
    {
        if ($id > 0) {
            Db::run('UPDATE `' . self::TABLE . '` SET `last_login_at` = NOW() WHERE `id` = ?', [$id]);
        }
    }

    public static function unlink(int $userId, string $provider): int
    {
        $statement = Db::run(
            'DELETE FROM `' . self::TABLE . '` WHERE `user_id` = ? AND `provider` = ?',
            [$userId, $provider]
        );

        return $statement->rowCount();
    }
}
