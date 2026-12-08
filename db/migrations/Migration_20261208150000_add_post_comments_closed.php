<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Флаг «комментарии закрыты» у записи.
 *
 * Старые комментарии остаются видимыми, новые не принимаются.
 */
final class Migration_20261208150000_add_post_comments_closed extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'posts', 'comments_closed')) {
            $this->addSql(
                "ALTER TABLE `posts`
                 ADD COLUMN `comments_closed` tinyint(1) NOT NULL DEFAULT 0 AFTER `in_sitemap`"
            );
        }
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `posts` DROP COLUMN `comments_closed`");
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
