<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Slug записи уникален в пределах языка, а не глобально: у переводов одной
 * статьи одинаковый адрес, различающийся только языковым префиксом.
 */
final class Migration_20261219130000_post_slug_per_locale extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "ALTER TABLE `posts`
                DROP INDEX `slug`,
                ADD UNIQUE KEY `posts_locale_slug` (`locale`, `slug`)"
        );

        $this->addSql(
            "ALTER TABLE `post_slugs`
                ADD COLUMN `locale` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ru' AFTER `slug`,
                DROP PRIMARY KEY,
                ADD PRIMARY KEY (`locale`, `slug`)"
        );

        $this->addSql(
            "UPDATE `post_slugs` s
                JOIN `posts` p ON p.`id` = s.`post_id`
                SET s.`locale` = p.`locale`"
        );
    }

    public function down(): void
    {
        $this->addSql(
            "ALTER TABLE `posts`
                DROP INDEX `posts_locale_slug`,
                ADD UNIQUE KEY `slug` (`slug`)"
        );

        $this->addSql(
            "ALTER TABLE `post_slugs`
                DROP PRIMARY KEY,
                ADD PRIMARY KEY (`slug`),
                DROP COLUMN `locale`"
        );
    }
}
