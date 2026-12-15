<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Просмотры записей: итог в posts.views (для списков и вывода на странице)
 * и разбивка по дням в post_views_daily (для аналитики за периоды).
 */
final class Migration_20261215180000_post_views extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'posts', 'views')) {
            $this->addSql('ALTER TABLE `posts` ADD COLUMN `views` int unsigned NOT NULL DEFAULT 0 AFTER `reading_minutes`');
        }

        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `post_views_daily` (
                `post_id` bigint unsigned NOT NULL,
                `day` date NOT NULL,
                `views` int unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`post_id`, `day`),
                KEY `post_views_daily_day` (`day`),
                CONSTRAINT `post_views_daily_post_fk` FOREIGN KEY (`post_id`)
                    REFERENCES `posts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql('DROP TABLE IF EXISTS `post_views_daily`');
        $this->addSql('ALTER TABLE `posts` DROP COLUMN `views`');
    }

    private function hasColumn(\PDO $db, string $table, string $column): bool
    {
        $statement = $db->prepare(
            "SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?"
        );
        $statement->execute([$table, $column]);

        return (int) $statement->fetchColumn() > 0;
    }
}
