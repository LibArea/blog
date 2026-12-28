<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Отметка «лучший ответ» у комментария.
 *
 * Включается свойством типа `best_answer` (по умолчанию у вопроса).
 * У одной записи лучшим может быть только один комментарий: модель снимает
 * прежнюю отметку перед установкой новой.
 */
final class Migration_20261228120000_add_comment_is_best extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'comments', 'is_best')) {
            $this->addSql(
                "ALTER TABLE `comments`
                 ADD COLUMN `is_best` tinyint(1) NOT NULL DEFAULT 0 AFTER `status`"
            );
        }
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `comments` DROP COLUMN `is_best`");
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
