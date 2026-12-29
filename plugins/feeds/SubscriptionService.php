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
     * Авторы для окна настройки ленты: поиск по имени, постранично,
     * сначала подписанные, затем по числу записей.
     *
     * @return array{items:list<array{id:int,username:string,avatar_path:?string,posts_count:int,subscribed:bool}>,page:int,pages:int,total:int,has_more:bool}
     */
    public function authorsPage(int $userId, string $query = '', int $page = 1, int $perPage = 20): array
    {
        $perPage = max(1, min(50, $perPage));
        $page = max(1, $page);
        $query = trim($query);

        try {
            $countRow = Db::run(
                'SELECT COUNT(*) AS `cnt`
                 FROM `users` u
                 WHERE u.`deleted_at` IS NULL AND u.`is_active` = 1 AND u.`id` <> ?
                   AND (? = \'\' OR LOWER(u.`username`) LIKE CONCAT(\'%\', LOWER(?), \'%\'))',
                [$userId, $query, $query]
            )->fetch();
            $total = (int) ($countRow['cnt'] ?? 0);
        } catch (\Throwable) {
            $total = 0;
        }

        $pages = max(1, (int) ceil($total / $perPage));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * $perPage;

        try {
            $rows = Db::run(
                'SELECT u.`id`, u.`username`, av.`path` AS `avatar_path`,
                        COUNT(DISTINCT p.`id`) AS `posts_count`,
                        CASE WHEN s.`author_id` IS NULL THEN 0 ELSE 1 END AS `subscribed`
                 FROM `users` u
                 LEFT JOIN `media` av ON av.`id` = u.`avatar_id`
                 LEFT JOIN `author_subscriptions` s
                        ON s.`author_id` = u.`id` AND s.`user_id` = ?
                 LEFT JOIN `entries` p
                        ON p.`author_id` = u.`id`
                       AND p.`type` = \'post\'
                       AND p.`status` = \'published\'
                       AND p.`visibility` = \'public\'
                       AND p.`deleted_at` IS NULL
                       AND (p.`published_at` IS NULL OR p.`published_at` <= NOW())
                 WHERE u.`deleted_at` IS NULL AND u.`is_active` = 1 AND u.`id` <> ?
                   AND (? = \'\' OR LOWER(u.`username`) LIKE CONCAT(\'%\', LOWER(?), \'%\'))
                 GROUP BY u.`id`, u.`username`, av.`path`, s.`author_id`
                 ORDER BY subscribed DESC, posts_count DESC, u.`username` ASC
                 LIMIT ' . $perPage . ' OFFSET ' . $offset,
                [$userId, $userId, $query, $query]
            )->fetchAll();
        } catch (\Throwable) {
            $rows = [];
        }

        $items = [];
        foreach ((array) $rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $username = trim((string) ($row['username'] ?? ''));
            if ($id > 0 && $username !== '') {
                $avatar = trim((string) ($row['avatar_path'] ?? ''));
                $items[] = [
                    'id' => $id,
                    'username' => $username,
                    'avatar_path' => $avatar !== '' ? $avatar : null,
                    'posts_count' => (int) ($row['posts_count'] ?? 0),
                    'subscribed' => (int) ($row['subscribed'] ?? 0) === 1,
                ];
            }
        }

        return [
            'items' => $items,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'has_more' => $page < $pages,
        ];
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
