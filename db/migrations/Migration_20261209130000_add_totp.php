<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Двухфакторная аутентификация (TOTP).
 *
 * users:
 *   - totp_enabled  — включена ли 2FA у пользователя
 *   - totp_secret   — зашифрованный секрет TOTP (base32-ключ)
 *   - totp_recovery — хеши одноразовых recovery-кодов (JSON)
 */
final class Migration_20261209130000_add_totp extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'users', 'totp_enabled')) {
            $this->addSql(
                "ALTER TABLE `users`
                 ADD COLUMN `totp_enabled` tinyint(1) NOT NULL DEFAULT 0 AFTER `registered_via`,
                 ADD COLUMN `totp_secret` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                 ADD COLUMN `totp_recovery` text COLLATE utf8mb4_unicode_ci DEFAULT NULL"
            );
        }
    }

    public function down(): void
    {
        $this->addSql(
            "ALTER TABLE `users`
             DROP COLUMN `totp_secret`,
             DROP COLUMN `totp_recovery`,
             DROP COLUMN `totp_enabled`"
        );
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