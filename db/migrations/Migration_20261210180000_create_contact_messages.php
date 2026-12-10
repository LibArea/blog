<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * contact_messages — сообщения с формы обратной связи.
 *
 * Копится в базе, админы видят их в админке и получают уведомление на сайте.
 */
final class Migration_20261210180000_create_contact_messages extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `contact_messages` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `user_id` bigint unsigned DEFAULT NULL,
                `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
                `email` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
                `subject` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
                `message` text COLLATE utf8mb4_unicode_ci NOT NULL,
                `ip_address` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `user_agent` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `is_read` tinyint(1) NOT NULL DEFAULT 0,
                `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `unread` (`is_read`, `id`),
                KEY `cleanup` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql('DROP TABLE IF EXISTS `contact_messages`');
    }
}
