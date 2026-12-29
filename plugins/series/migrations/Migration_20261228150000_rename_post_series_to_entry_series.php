<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Таблица серий: post_series -> entry_series, post_id -> entry_id.
 */
final class Migration_20261228150000_rename_post_series_to_entry_series extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql('RENAME TABLE `post_series` TO `entry_series`');
        $this->addSql('ALTER TABLE `entry_series` CHANGE COLUMN `post_id` `entry_id` bigint unsigned NOT NULL');
    }

    public function down(): void
    {
        $this->addSql('ALTER TABLE `entry_series` CHANGE COLUMN `entry_id` `post_id` bigint unsigned NOT NULL');
        $this->addSql('RENAME TABLE `entry_series` TO `post_series`');
    }
}
