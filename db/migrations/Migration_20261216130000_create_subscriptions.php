<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Полиморфные подписки пользователей: ветки комментариев, авторы, категории, теги.
 */
final class Migration_20261216130000_create_subscriptions extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `subscriptions` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `target_type` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
                `target_id` bigint unsigned NOT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_user_target` (`user_id`, `target_type`, `target_id`),
                KEY `target_lookup` (`target_type`, `target_id`),
                KEY `user_lookup` (`user_id`),
                CONSTRAINT `subscriptions_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql("DROP TABLE IF EXISTS `subscriptions`");
    }
}
