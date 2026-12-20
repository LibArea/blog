<?php

declare(strict_types=1);

namespace Plugins\Feeds;

use App\Models\Db;

/**
 * Подписки читателя на авторов.
 *
 * Все методы опираются на таблицу `author_subscriptions` из миграции плагина.
 */
final class SubscriptionService
{
    public function isSubscribed(int $userId, int $authorId): bool
    {
        $row = Db::run(
            'SELECT `id` FROM `author_subscriptions`
             WHERE `user_id` = ? AND `author_id` = ? LIMIT 1',
            [$userId, $authorId]
        )->fetch();

        return (bool) $row;
    }

    public function subscribe(int $userId, int $authorId): void
    {
        Db::run(
            'INSERT IGNORE INTO `author_subscriptions` (`user_id`, `author_id`)
             VALUES (?, ?)',
            [$userId, $authorId]
        );
    }

    public function unsubscribe(int $userId, int $authorId): void
    {
        Db::run(
            'DELETE FROM `author_subscriptions`
             WHERE `user_id` = ? AND `author_id` = ?',
            [$userId, $authorId]
        );
    }

    /**
     * Авторы, на которых подписан читатель, новые подписки сверху.
     *
     * @return list<array{id:int,username:string}>
     */
    public function subscribedAuthors(int $userId): array
    {
        if ($userId < 1) {
            return [];
        }

        try {
            $rows = Db::run(
                'SELECT u.`id`, u.`username`
                 FROM `author_subscriptions` s
                 JOIN `users` u ON u.`id` = s.`author_id`
                 WHERE s.`user_id` = ? AND u.`deleted_at` IS NULL AND u.`is_active` = 1
                 ORDER BY s.`id` DESC',
                [$userId]
            )->fetchAll();
        } catch (\Throwable) {
            return [];
        }

        $authors = [];
        foreach ((array) $rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $username = trim((string) ($row['username'] ?? ''));
            if ($id > 0 && $username !== '') {
                $authors[] = ['id' => $id, 'username' => $username];
            }
        }

        return $authors;
    }
}
