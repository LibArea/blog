<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Таблица плагина feeds: подписки читателей на авторов.
 */
final class Migration_20261219120000_create_subscription_tables extends StandardMigration
{
    public function up(\PDO $db): void
    {
        // Подписки читателя на авторов (для ленты «Моя лента»).
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `author_subscriptions` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `author_id` int unsigned NOT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `author_subscriptions_unique` (`user_id`, `author_id`),
                KEY `author_subscriptions_author` (`author_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql("DROP TABLE IF EXISTS `author_subscriptions`");
    }
}
