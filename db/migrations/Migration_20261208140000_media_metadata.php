<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Метаданные медиафайлов: владелец, назначение и уникальность пути.
 *
 * Старые записи размечаются по фактическим путям: аватары — из users.avatar_id,
 * остальное — материалы постов.
 */
final class Migration_20261208140000_media_metadata extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'media', 'user_id')) {
            $this->addSql("ALTER TABLE `media` ADD COLUMN `user_id` int unsigned DEFAULT NULL AFTER `disk`");
        }

        if (!$this->hasColumn($db, 'media', 'purpose')) {
            $this->addSql("ALTER TABLE `media` ADD COLUMN `purpose` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'post' AFTER `user_id`");
        }

        if (!$this->hasIndex($db, 'media', 'uniq_path')) {
            $this->addSql("ALTER TABLE `media` ADD UNIQUE KEY `uniq_path` (`path`)");
        }

        $this->addSql(
            "UPDATE `media` m
             JOIN `users` u ON u.`avatar_id` = m.`id`
             SET m.`purpose` = 'avatar', m.`user_id` = u.`id`"
        );
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `media` DROP INDEX `uniq_path`");
        $this->addSql("ALTER TABLE `media` DROP COLUMN `purpose`");
        $this->addSql("ALTER TABLE `media` DROP COLUMN `user_id`");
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

    private function hasIndex(\PDO $db, string $table, string $index): bool
    {
        $statement = $db->prepare(
            "SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?"
        );
        $statement->execute([$table, $index]);

        return (int) $statement->fetchColumn() > 0;
    }
}
