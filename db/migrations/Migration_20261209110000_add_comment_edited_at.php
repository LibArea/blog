<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Отметка последней правки комментария.
 *
 * Нужна, чтобы показать «изменено» и отличать свежую правку от исходного текста.
 */
final class Migration_20261209110000_add_comment_edited_at extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'comments', 'edited_at')) {
            $this->addSql(
                "ALTER TABLE `comments`
                 ADD COLUMN `edited_at` timestamp NULL DEFAULT NULL AFTER `updated_at`"
            );
        }
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `comments` DROP COLUMN `edited_at`");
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
