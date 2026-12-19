<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Ядро оплаты: заказы, попытки оплаты, журнал событий и выданные доступы.
 *
 * Платная запись хранит цену в копейках (`posts.price`) и валюту.
 * Доступ к закрытому материалу — запись в `access_grants` с привязкой к заказу.
 */
final class Migration_20261219090000_create_payments extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `payment_orders` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned DEFAULT NULL,
                `email` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `kind` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
                `resource_type` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `resource_id` bigint unsigned DEFAULT NULL,
                `title` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
                `amount` int unsigned NOT NULL,
                `currency` char(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'RUB',
                `status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
                `provider` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                `paid_at` timestamp NULL DEFAULT NULL,
                `cancelled_at` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `orders_user_status` (`user_id`, `status`),
                KEY `orders_kind_status` (`kind`, `status`),
                KEY `orders_resource` (`resource_type`, `resource_id`),
                KEY `orders_created` (`created_at`),
                CONSTRAINT `payment_orders_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `payments` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `order_id` bigint unsigned NOT NULL,
                `provider` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
                `provider_payment_id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
                `status` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
                `amount` int unsigned NOT NULL,
                `currency` char(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'RUB',
                `confirmation_url` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                `paid_at` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `payments_provider_external` (`provider`, `provider_payment_id`),
                KEY `payments_order` (`order_id`),
                KEY `payments_status` (`status`),
                CONSTRAINT `payments_order_fk` FOREIGN KEY (`order_id`) REFERENCES `payment_orders` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `payment_events` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `order_id` bigint unsigned DEFAULT NULL,
                `payment_id` bigint unsigned DEFAULT NULL,
                `provider` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
                `external_event_id` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `event_type` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
                `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
                `processed_at` timestamp NULL DEFAULT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `payment_events_provider_event` (`provider`, `external_event_id`),
                KEY `payment_events_order` (`order_id`),
                KEY `payment_events_payment` (`payment_id`),
                CONSTRAINT `payment_events_order_fk` FOREIGN KEY (`order_id`) REFERENCES `payment_orders` (`id`) ON DELETE SET NULL,
                CONSTRAINT `payment_events_payment_fk` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `access_grants` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `resource_type` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
                `resource_id` bigint unsigned NOT NULL,
                `grant_type` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'purchase',
                `order_id` bigint unsigned DEFAULT NULL,
                `expires_at` timestamp NULL DEFAULT NULL,
                `revoked_at` timestamp NULL DEFAULT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `grants_user_resource` (`user_id`, `resource_type`, `resource_id`, `revoked_at`, `expires_at`),
                KEY `grants_order` (`order_id`),
                CONSTRAINT `access_grants_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
                CONSTRAINT `access_grants_order_fk` FOREIGN KEY (`order_id`) REFERENCES `payment_orders` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $this->addSql(
            "ALTER TABLE `posts`
                ADD COLUMN `price` int unsigned NOT NULL DEFAULT 0 AFTER `visibility`,
                ADD COLUMN `currency` char(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'RUB' AFTER `price`"
        );
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `posts` DROP COLUMN `currency`, DROP COLUMN `price`");
        $this->addSql('DROP TABLE IF EXISTS `access_grants`');
        $this->addSql('DROP TABLE IF EXISTS `payment_events`');
        $this->addSql('DROP TABLE IF EXISTS `payments`');
        $this->addSql('DROP TABLE IF EXISTS `payment_orders`');
    }
}
