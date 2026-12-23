<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Таблицы плагина newsletter: подписчики, выпуски и очередь отправки.
 */
final class Migration_20261223180000_create_newsletter_tables extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `newsletter_subscribers` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `email` varchar(190) COLLATE utf8mb4_unicode_ci NOT NULL,
                `status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
                `token` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
                `locale` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `source` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                `confirmed_at` timestamp NULL DEFAULT NULL,
                `unsubscribed_at` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `newsletter_subscribers_email` (`email`),
                UNIQUE KEY `newsletter_subscribers_token` (`token`),
                KEY `newsletter_subscribers_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `newsletter_campaigns` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `post_id` bigint unsigned DEFAULT NULL,
                `subject` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
                `status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft',
                `total` int unsigned NOT NULL DEFAULT 0,
                `sent` int unsigned NOT NULL DEFAULT 0,
                `failed` int unsigned NOT NULL DEFAULT 0,
                `created_by` int unsigned DEFAULT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                `started_at` timestamp NULL DEFAULT NULL,
                `finished_at` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `newsletter_campaigns_status` (`status`),
                KEY `newsletter_campaigns_post` (`post_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `newsletter_queue` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `campaign_id` bigint unsigned NOT NULL,
                `subscriber_id` bigint unsigned NOT NULL,
                `email` varchar(190) COLLATE utf8mb4_unicode_ci NOT NULL,
                `status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
                `attempts` tinyint unsigned NOT NULL DEFAULT 0,
                `error` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `sent_at` timestamp NULL DEFAULT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `newsletter_queue_campaign_subscriber` (`campaign_id`, `subscriber_id`),
                KEY `newsletter_queue_status` (`status`),
                CONSTRAINT `newsletter_queue_campaign_fk` FOREIGN KEY (`campaign_id`) REFERENCES `newsletter_campaigns` (`id`) ON DELETE CASCADE,
                CONSTRAINT `newsletter_queue_subscriber_fk` FOREIGN KEY (`subscriber_id`) REFERENCES `newsletter_subscribers` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql("DROP TABLE IF EXISTS `newsletter_queue`");
        $this->addSql("DROP TABLE IF EXISTS `newsletter_campaigns`");
        $this->addSql("DROP TABLE IF EXISTS `newsletter_subscribers`");
    }
}
