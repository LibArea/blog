<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Причина снимка в истории версий: save, restore, autosave.
 *
 * Колонка добавляется только если её ещё нет — миграция безопасна для баз,
 * где схема собиралась вручную.
 */
final class Migration_20261208090000_add_revision_reason extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'post_revisions', 'reason')) {
            $this->addSql(
                "ALTER TABLE `post_revisions`
                 ADD COLUMN `reason` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'save' AFTER `created_by`"
            );
        }
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `post_revisions` DROP COLUMN `reason`");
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
