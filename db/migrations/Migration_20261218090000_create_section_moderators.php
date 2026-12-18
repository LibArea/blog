<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Модераторы разделов: пользователь ↔ категория.
 *
 * Заменяет хранение назначений в настройке `moderation.section_moderators`
 * (JSON) на отдельную таблицу. Перенос старых значений выполняет установщик
 * после применения SQL миграций (`Installer::importLegacySectionModerators()`):
 * библиотека phphleb/migration сначала собирает SQL всех миграций, а затем
 * выполняет их, поэтому запросы к таблицам внутри up() ещё видят старую схему.
 */
final class Migration_20261218090000_create_section_moderators extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `section_moderators` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `category_id` bigint unsigned NOT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_user_category` (`user_id`, `category_id`),
                KEY `category_lookup` (`category_id`),
                KEY `user_lookup` (`user_id`),
                CONSTRAINT `section_moderators_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
                CONSTRAINT `section_moderators_category_fk` FOREIGN KEY (`category_id`) REFERENCES `taxonomies` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql("DROP TABLE IF EXISTS `section_moderators`");
    }
}
