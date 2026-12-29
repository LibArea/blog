<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Журнал кармы: полиморфный тип цели post -> entry.
 */
final class Migration_20261228170000_karma_target_type_entry extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql("UPDATE `karma_log` SET `target_type` = 'entry' WHERE `target_type` = 'post'");
    }

    public function down(): void
    {
        $this->addSql("UPDATE `karma_log` SET `target_type` = 'post' WHERE `target_type` = 'entry'");
    }
}
