<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Индекс таблицы рассылок: newsletter_campaigns_post -> newsletter_campaigns_entry.
 */
final class Migration_20261228160000_rename_newsletter_indexes extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql('ALTER TABLE `newsletter_campaigns` RENAME INDEX `newsletter_campaigns_post` TO `newsletter_campaigns_entry`');
    }

    public function down(): void
    {
        $this->addSql('ALTER TABLE `newsletter_campaigns` RENAME INDEX `newsletter_campaigns_entry` TO `newsletter_campaigns_post`');
    }
}
