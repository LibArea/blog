<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Очередь рассылки: владелец и время захвата задания обработчиком.
 */
final class Migration_20261228180000_add_queue_claim_fields extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql('ALTER TABLE `newsletter_queue` ADD COLUMN `claim_token` varchar(64) DEFAULT NULL AFTER `status`');
        $this->addSql('ALTER TABLE `newsletter_queue` ADD COLUMN `claimed_at` timestamp NULL DEFAULT NULL AFTER `claim_token`');
    }

    public function down(): void
    {
        $this->addSql('ALTER TABLE `newsletter_queue` DROP COLUMN `claimed_at`');
        $this->addSql('ALTER TABLE `newsletter_queue` DROP COLUMN `claim_token`');
    }
}
