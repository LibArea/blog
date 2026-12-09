<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Страницы авторов.
 *
 * users.show_author_page — показывать ли публичную страницу автора (/author/{username}).
 * По умолчанию 1 (открыта); автор может скрыть свою страницу.
 */
final class Migration_20261209140000_add_author_page extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'users', 'show_author_page')) {
            $this->addSql(
                "ALTER TABLE `users`
                 ADD COLUMN `show_author_page` tinyint(1) NOT NULL DEFAULT 1 AFTER `notify_replies`"
            );
        }
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `users` DROP COLUMN `show_author_page`");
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