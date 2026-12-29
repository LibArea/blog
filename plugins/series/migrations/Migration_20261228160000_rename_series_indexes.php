<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Индексы и FK таблицы серий: post_series_* -> entry_series_*.
 */
final class Migration_20261228160000_rename_series_indexes extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql('ALTER TABLE `entry_series` DROP FOREIGN KEY `post_series_series_fk`');
        $this->addSql('ALTER TABLE `entry_series` RENAME INDEX `post_series_series` TO `entry_series_series`');
        $this->addSql('ALTER TABLE `entry_series` RENAME INDEX `post_series_order` TO `entry_series_order`');
        $this->addSql(
            'ALTER TABLE `entry_series` ADD CONSTRAINT `entry_series_series_fk` '
            . 'FOREIGN KEY (`series_id`) REFERENCES `series` (`id`) ON DELETE CASCADE'
        );
    }

    public function down(): void
    {
        $this->addSql('ALTER TABLE `entry_series` DROP FOREIGN KEY `entry_series_series_fk`');
        $this->addSql('ALTER TABLE `entry_series` RENAME INDEX `entry_series_series` TO `post_series_series`');
        $this->addSql('ALTER TABLE `entry_series` RENAME INDEX `entry_series_order` TO `post_series_order`');
        $this->addSql(
            'ALTER TABLE `entry_series` ADD CONSTRAINT `post_series_series_fk` '
            . 'FOREIGN KEY (`series_id`) REFERENCES `series` (`id`) ON DELETE CASCADE'
        );
    }
}
