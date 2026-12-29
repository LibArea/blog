<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Закладки: полиморфный тип цели post -> entry.
 */
final class Migration_20261228170000_bookmarks_target_type_entry extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql("UPDATE `user_bookmarks` SET `target_type` = 'entry' WHERE `target_type` = 'post'");
        $this->addSql("ALTER TABLE `user_bookmarks` ALTER COLUMN `target_type` SET DEFAULT 'entry'");
    }

    public function down(): void
    {
        $this->addSql("UPDATE `user_bookmarks` SET `target_type` = 'post' WHERE `target_type` = 'entry'");
        $this->addSql("ALTER TABLE `user_bookmarks` ALTER COLUMN `target_type` SET DEFAULT 'post'");
    }
}
