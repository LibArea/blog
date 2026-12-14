<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * user_meta — значения дополнительных полей профиля.
 *
 * Схема полей задаётся в админке (настройка `profile.fields`), а значения
 * хранятся по ключам в этой таблице. Удаление пользователя уносит его поля.
 */
final class Migration_20261214120000_create_user_meta extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `user_meta` (
                `user_id` int unsigned NOT NULL,
                `meta_key` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
                `meta_value` longtext COLLATE utf8mb4_unicode_ci NULL,
                PRIMARY KEY (`user_id`, `meta_key`),
                KEY `user_meta_key` (`meta_key`),
                CONSTRAINT `user_meta_user_fk` FOREIGN KEY (`user_id`)
                    REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql('DROP TABLE IF EXISTS `user_meta`');
    }
}