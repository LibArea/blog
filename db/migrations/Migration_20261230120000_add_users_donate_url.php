<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * users.donate_url — внешняя HTTPS-ссылка для донатов из профиля автора.
 */
final class Migration_20261230120000_add_users_donate_url extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $exists = $this->hasColumn($db, 'donate_url');
        if (!$exists) {
            $this->addSql(
                "ALTER TABLE `users`
                 ADD COLUMN `donate_url` varchar(500) COLLATE utf8mb4_unicode_ci NULL AFTER `about`"
            );
        }
    }

    public function down(): void
    {
        $this->addSql('ALTER TABLE `users` DROP COLUMN `donate_url`');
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
