<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * post_authors — соавторы записи.
 *
 * Владелец остаётся в posts.author_id; таблица хранит только дополнительных
 * участников. Пара (post_id, user_id) уникальна.
 */
final class Migration_20261213150000_add_post_authors extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `post_authors` (
                `post_id` bigint unsigned NOT NULL,
                `user_id` int unsigned NOT NULL,
                `role` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT 'coauthor',
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`post_id`, `user_id`),
                KEY `user_id` (`user_id`),
                CONSTRAINT `post_authors_post` FOREIGN KEY (`post_id`) REFERENCES `posts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `post_authors_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql('DROP TABLE IF EXISTS `post_authors`');
    }
}
