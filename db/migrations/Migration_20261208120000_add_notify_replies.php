<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Флаг «уведомлять об ответах на комментарии» в профиле пользователя.
 *
 * Колонка добавляется только если её ещё нет — миграция безопасна для баз,
 * где схема собиралась вручную.
 */
final class Migration_20261208120000_add_notify_replies extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'users', 'notify_replies')) {
            $this->addSql(
                "ALTER TABLE `users`
                 ADD COLUMN `notify_replies` tinyint(1) NOT NULL DEFAULT 1 AFTER `is_active`"
            );
        }
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `users` DROP COLUMN `notify_replies`");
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
