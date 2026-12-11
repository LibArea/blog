<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Роль editor в users.role.
 *
 * Возможности редактора (см. config/capabilities.php) появились раньше, чем
 * значение в enum: назначить роль было нельзя — MySQL отклонял UPDATE.
 * Значение добавляется в конец, существующие строки не меняются.
 */
final class Migration_20261210200000_add_editor_role extends StandardMigration
{
    private const COLUMN = "enum('user','moderator','editor','admin')
        COLLATE utf8mb4_unicode_ci DEFAULT 'user'";

    public function up(\PDO $db): void
    {
        if ($this->hasEditor($db)) {
            return;
        }

        $this->addSql("ALTER TABLE `users` MODIFY `role` " . self::COLUMN);
    }

    public function down(): void
    {
        $this->addSql("UPDATE `users` SET `role` = 'moderator' WHERE `role` = 'editor'");
        $this->addSql("ALTER TABLE `users` MODIFY `role` enum('user','moderator','admin')
            COLLATE utf8mb4_unicode_ci DEFAULT 'user'");
    }

    private function hasEditor(\PDO $db): bool
    {
        $statement = $db->prepare(
            "SELECT `column_type` FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'role'"
        );
        $statement->execute();
        $type = (string) $statement->fetchColumn();

        return str_contains($type, "'editor'");
    }
}
