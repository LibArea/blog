<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * users.about — текст «О себе» на публичной странице автора.
 *
 * Хранится в users, а не user_meta: поле читается вместе с профилем
 * и выводится на странице автора без дополнительных запросов.
 */
final class Migration_20261213170000_add_users_about extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $exists = $this->hasColumn($db, 'about');
        if (!$exists) {
            $this->addSql(
                "ALTER TABLE `users`
                 ADD COLUMN `about` text COLLATE utf8mb4_unicode_ci NULL AFTER `email`"
            );
        }
    }

    public function down(): void
    {
        $this->addSql('ALTER TABLE `users` DROP COLUMN `about`');
    }

    private function hasColumn(\PDO $db, string $column): bool
    {
        $statement = $db->prepare(
            "SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = ?"
        );
        $statement->execute([$column]);

        return (int) $statement->fetchColumn() > 0;
    }
}