<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Флаг «закрепить запись».
 *
 * Закреплённые записи идут первыми в ленте, рубриках, тегах и архиве,
 * внутри группы сохраняется обычная сортировка по дате публикации.
 */
final class Migration_20261208170000_add_post_pinned extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'posts', 'is_pinned')) {
            $this->addSql(
                "ALTER TABLE `posts`
                 ADD COLUMN `is_pinned` tinyint(1) NOT NULL DEFAULT 0 AFTER `in_sitemap`,
                 ADD INDEX `is_pinned` (`is_pinned`, `published_at`)"
            );
        }
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `posts` DROP INDEX `is_pinned`, DROP COLUMN `is_pinned`");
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
