<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Таблицы плагина series: серия как сущность и связь записей с сериями.
 */
final class Migration_20261225120000_create_series_tables extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `series` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `slug` varchar(191) NOT NULL,
                `title` varchar(255) NOT NULL,
                `owner_id` int unsigned NOT NULL DEFAULT 0,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `series_slug_unique` (`slug`),
                KEY `series_owner` (`owner_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `post_series` (
                `post_id` bigint unsigned NOT NULL,
                `series_id` bigint unsigned NOT NULL,
                `position` int unsigned NOT NULL DEFAULT 1,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`post_id`),
                KEY `post_series_series` (`series_id`),
                KEY `post_series_order` (`series_id`, `position`),
                CONSTRAINT `post_series_series_fk` FOREIGN KEY (`series_id`) REFERENCES `series` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql("DROP TABLE IF EXISTS `post_series`");
        $this->addSql("DROP TABLE IF EXISTS `series`");
    }
}
