<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Таблицы кармы: журнал событий и итоговая сумма по пользователям.
 */
final class Migration_20261216120000_create_karma_tables extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `karma_log` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `target_type` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
                `target_id` bigint unsigned NOT NULL,
                `actor_key` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
                `kind` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
                `action` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
                `delta` int NOT NULL DEFAULT 0,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `karma_log_user` (`user_id`),
                KEY `karma_log_target` (`target_type`, `target_id`),
                CONSTRAINT `karma_log_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `user_karma` (
                `user_id` int unsigned NOT NULL,
                `score` int NOT NULL DEFAULT 0,
                `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`user_id`),
                CONSTRAINT `user_karma_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql("DROP TABLE IF EXISTS `user_karma`");
        $this->addSql("DROP TABLE IF EXISTS `karma_log`");
    }
}
