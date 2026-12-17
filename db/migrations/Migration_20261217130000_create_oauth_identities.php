<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Привязка внешних аккаунтов (Яндекс ID, VK ID, провайдеры плагинов) к пользователю.
 *
 * Один внешний аккаунт может быть привязан только к одному пользователю, а у
 * пользователя — не больше одной привязки на каждого провайдера.
 */
final class Migration_20261217130000_create_oauth_identities extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if ($this->hasTable($db, 'oauth_identities')) {
            return;
        }

        $this->addSql(
            "CREATE TABLE `oauth_identities` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `provider` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
                `provider_user_id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
                `email` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                `last_login_at` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_provider_user` (`provider`, `provider_user_id`),
                UNIQUE KEY `uniq_user_provider` (`user_id`, `provider`),
                CONSTRAINT `oauth_identities_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql('DROP TABLE IF EXISTS `oauth_identities`');
    }

    private function hasTable(\PDO $db, string $table): bool
    {
        $statement = $db->prepare(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = ?"
        );
        $statement->execute([$table]);

        return (int) $statement->fetchColumn() > 0;
    }
}
