<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Таблица плагина bookmarks: личные закладки читателей («Читать позже»).
 */
final class Migration_20261224120000_create_user_bookmarks_table extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `user_bookmarks` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `target_type` varchar(32) NOT NULL DEFAULT 'post',
                `target_id` bigint unsigned NOT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `user_bookmarks_unique` (`user_id`, `target_type`, `target_id`),
                KEY `user_bookmarks_target` (`target_type`, `target_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql("DROP TABLE IF EXISTS `user_bookmarks`");
    }
}
