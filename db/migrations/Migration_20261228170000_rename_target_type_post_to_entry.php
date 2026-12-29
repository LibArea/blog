<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Полиморфная цель реакций и уведомлений: post -> entry.
 * Старые значения post продолжают приниматься кодом как алиас.
 */
final class Migration_20261228170000_rename_target_type_post_to_entry extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql("UPDATE `reactions` SET `target_type` = 'entry' WHERE `target_type` = 'post'");
        $this->addSql("UPDATE `notifications` SET `target_type` = 'entry' WHERE `target_type` = 'post'");
    }

    public function down(): void
    {
        $this->addSql("UPDATE `reactions` SET `target_type` = 'post' WHERE `target_type` = 'entry'");
        $this->addSql("UPDATE `notifications` SET `target_type` = 'post' WHERE `target_type` = 'entry'");
    }
}
