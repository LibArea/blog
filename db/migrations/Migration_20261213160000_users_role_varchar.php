<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Пользовательские роли: users.role больше не enum, чтобы можно было
 * назначать роли, созданные в админке.
 */
final class Migration_20261213160000_users_role_varchar extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql("ALTER TABLE `users` MODIFY `role` varchar(50) NOT NULL DEFAULT 'user'");
    }

    public function down(): void
    {
        $this->addSql("UPDATE `users` SET `role` = 'user' WHERE `role` NOT IN ('user', 'moderator', 'editor', 'admin')");
        $this->addSql("ALTER TABLE `users` MODIFY `role` enum('user','moderator','editor','admin') NOT NULL DEFAULT 'user'");
    }
}
