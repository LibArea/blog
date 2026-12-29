<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Ссылка исходящей задачи webmention на конкретную запись: перед отправкой
 * проверяется та же языковая версия, а не только slug.
 */
final class Migration_20261228200000_webmention_outbox_entry_id extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'webmentions_outbox', 'entry_id')) {
            $this->addSql(
                "ALTER TABLE `webmentions_outbox`
                 ADD COLUMN `entry_id` bigint unsigned DEFAULT NULL AFTER `id`,
                 ADD KEY `entry_id` (`entry_id`)"
            );
        }
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `webmentions_outbox` DROP INDEX `entry_id`");
        $this->addSql("ALTER TABLE `webmentions_outbox` DROP COLUMN `entry_id`");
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
}
