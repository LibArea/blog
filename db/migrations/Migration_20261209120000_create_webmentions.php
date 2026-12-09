<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Webmention: входящие упоминания и очередь исходящих.
 *
 * Входящие (webmentions) — уведомления внешних сайтов «я сослался на твой пост».
 * Исходящие (webmentions_outbox) — наша очередь оповещений другим сайтам,
 * когда мы ссылаемся на них в контенте.
 */
final class Migration_20261209120000_create_webmentions extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `webmentions` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `post_id` bigint unsigned DEFAULT NULL,
                `source` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
                `target` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
                `type` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT 'mention',
                `author_name` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `author_url` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `content_text` text COLLATE utf8mb4_unicode_ci,
                `status` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT 'pending',
                `ip_address` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `post_id` (`post_id`,`status`,`created_at`),
                KEY `status` (`status`,`created_at`),
                UNIQUE KEY `uniq_source_target` (`source`(191),`target`(191))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `webmentions_outbox` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `source` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
                `target` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
                `endpoint` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `status` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT 'pending',
                `attempts` int unsigned NOT NULL DEFAULT 0,
                `last_error` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `status_attempts` (`status`,`attempts`,`created_at`),
                UNIQUE KEY `uniq_source_target` (`source`(191),`target`(191))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql('DROP TABLE IF EXISTS `webmentions_outbox`');
        $this->addSql('DROP TABLE IF EXISTS `webmentions`');
    }
}