<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * users.notify_activity — уведомления на сайте о комментариях к своим
 * статьям и упоминаниях (webmention). Ответы на комментарии приходят всегда.
 */
final class Migration_20261210170000_add_notify_activity extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'users', 'notify_activity')) {
            $this->addSql(
                "ALTER TABLE `users`
                 ADD COLUMN `notify_activity` tinyint(1) NOT NULL DEFAULT 1 AFTER `notify_replies`"
            );
        }
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `users` DROP COLUMN `notify_activity`");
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
