<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Аватар пользователя и подтверждение email.
 *
 * Существующим аккаунтам email считается подтверждённым, чтобы обновление
 * не блокировало комментарии у уже зарегистрированных читателей.
 */
final class Migration_20261208130000_add_avatar_and_email_verification extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'users', 'avatar_id')) {
            $this->addSql("ALTER TABLE `users` ADD COLUMN `avatar_id` int unsigned DEFAULT NULL AFTER `notify_replies`");
        }

        if (!$this->hasColumn($db, 'users', 'email_verified_at')) {
            $this->addSql("ALTER TABLE `users` ADD COLUMN `email_verified_at` timestamp NULL DEFAULT NULL AFTER `avatar_id`");
        }

        if (!$this->hasColumn($db, 'users', 'email_verify_hash')) {
            $this->addSql("ALTER TABLE `users` ADD COLUMN `email_verify_hash` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `email_verified_at`");
        }

        $this->addSql("UPDATE `users` SET `email_verified_at` = COALESCE(`created_at`, NOW()) WHERE `email_verified_at` IS NULL");
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `users` DROP COLUMN `email_verify_hash`");
        $this->addSql("ALTER TABLE `users` DROP COLUMN `email_verified_at`");
        $this->addSql("ALTER TABLE `users` DROP COLUMN `avatar_id`");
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
