<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Аренда задачи исходящего Webmention.
 *
 * webmentions_outbox.locked_at — время захвата задачи обработчиком.
 * Если процесс упал посреди отправки, аренда истекает (10 минут)
 * и задача снова доступна, а не висит вечно.
 */
final class Migration_20261210150000_add_outbox_lock extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'webmentions_outbox', 'locked_at')) {
            $this->addSql(
                "ALTER TABLE `webmentions_outbox`
                 ADD COLUMN `locked_at` timestamp NULL DEFAULT NULL AFTER `last_error`"
            );
        }
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `webmentions_outbox` DROP COLUMN `locked_at`");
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
