<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Защита от повторного использования TOTP-кода.
 *
 * users.totp_last_step хранит номер последнего успешно принятого шага
 * времени (unix-время / 30). Код внутри окна ±1 шаг валиден ~90 секунд —
 * без этого поля его можно было использовать повторно (replay).
 */
final class Migration_20261210120000_add_totp_last_step extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'users', 'totp_last_step')) {
            $this->addSql(
                "ALTER TABLE `users`
                 ADD COLUMN `totp_last_step` bigint unsigned NOT NULL DEFAULT 0 AFTER `totp_recovery`"
            );
        }
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `users` DROP COLUMN `totp_last_step`");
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
