<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Рассылки: newsletter_campaigns.post_id -> entry_id.
 */
final class Migration_20261228150000_rename_newsletter_post_id extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql('ALTER TABLE `newsletter_campaigns` CHANGE COLUMN `post_id` `entry_id` bigint unsigned DEFAULT NULL');
    }

    public function down(): void
    {
        $this->addSql('ALTER TABLE `newsletter_campaigns` CHANGE COLUMN `entry_id` `post_id` bigint unsigned DEFAULT NULL');
    }
}
