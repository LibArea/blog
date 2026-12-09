<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Мягкое удаление комментариев.
 *
 * Удалённая запись остаётся в таблице с отметкой `deleted_at`: её можно
 * вернуть SQL-запросом, а ответы других авторов не пропадают вместе с ней.
 */
final class Migration_20261209100000_add_comment_deleted_at extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'comments', 'deleted_at')) {
            $this->addSql(
                "ALTER TABLE `comments`
                 ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL AFTER `updated_at`,
                 ADD INDEX `deleted_at` (`post_id`, `status`, `deleted_at`)"
            );
        }
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `comments` DROP INDEX `deleted_at`, DROP COLUMN `deleted_at`");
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
