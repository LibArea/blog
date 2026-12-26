<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Привязки внешних аккаунтов (Яндекс ID, VK ID, провайдеры плагинов) к пользователю.
 */
final class OAuthIdentity
{
    private const TABLE = 'oauth_identities';

    private const COLUMNS = '`id`, `user_id`, `provider`, `provider_user_id`, `email`, `created_at`, `last_login_at`';

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function findByProvider(string $provider, string $providerUserId): ?array
    {
        $row = $this->db->run(
            'SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` WHERE `provider` = ? AND `provider_user_id` = ? LIMIT 1',
            [$provider, $providerUserId]
        )->fetch();

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findForUser(int $userId, string $provider): ?array
    {
        $row = $this->db->run(
            'SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` WHERE `user_id` = ? AND `provider` = ? LIMIT 1',
            [$userId, $provider]
        )->fetch();

        return is_array($row) ? $row : null;
    }

    /** @return array<int, array<string, mixed>> */
    public function allForUser(int $userId): array
    {
        $rows = $this->db->run(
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
    public function link(int $userId, string $provider, string $providerUserId, ?string $email): bool
    {
        if ($userId < 1 || $provider === '' || $providerUserId === '') {
            return false;
        }

        $db = $this->db;

        try {
            return (bool) $db->transaction(function () use ($userId, $provider, $providerUserId, $email, $db): bool {
                $existing = $this->findByProvider($provider, $providerUserId);
                if ($existing !== null) {
                    if ((int) $existing['user_id'] !== $userId) {
                        return false;
                    }

                    $db->run(
                        'UPDATE `' . self::TABLE . '` SET `email` = ? WHERE `id` = ?',
                        [$email, (int) $existing['id']]
                    );

                    return true;
                }

                $own = $this->findForUser($userId, $provider);
                if ($own !== null) {
                    $db->run('DELETE FROM `' . self::TABLE . '` WHERE `id` = ?', [(int) $own['id']]);
                }

                $db->run(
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

    public function touchLogin(int $id): void
    {
        if ($id > 0) {
            $this->db->run('UPDATE `' . self::TABLE . '` SET `last_login_at` = NOW() WHERE `id` = ?', [$id]);
        }
    }

    public function unlink(int $userId, string $provider): int
    {
        $statement = $this->db->run(
            'DELETE FROM `' . self::TABLE . '` WHERE `user_id` = ? AND `provider` = ?',
            [$userId, $provider]
        );

        return $statement->rowCount();
    }
}
