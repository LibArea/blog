<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * История slug записей: старые адреса ведут на новый 301-редиректом,
 * а новые записи не занимают чужой прежний адрес.
 */
final class Migration_20261215170000_post_slugs extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `post_slugs` (
                `slug` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
                `post_id` bigint unsigned NOT NULL,
                `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`slug`),
                KEY `post_slugs_post_id` (`post_id`),
                CONSTRAINT `post_slugs_post_fk` FOREIGN KEY (`post_id`)
                    REFERENCES `posts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql('DROP TABLE IF EXISTS `post_slugs`');
    }
}
