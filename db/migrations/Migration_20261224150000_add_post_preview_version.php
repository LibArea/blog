<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Версия секретной ссылки предпросмотра черновика.
 *
 * Токен /preview/{id}/{token} учитывает номер версии: кнопка «Обновить ссылку»
 * в админке увеличивает его, и ранее отправленные ссылки перестают работать.
 * Для версии 0 формула прежняя, поэтому старые ссылки не ломаются.
 */
final class Migration_20261224150000_add_post_preview_version extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'posts', 'preview_version')) {
            $this->addSql(
                "ALTER TABLE `posts`
                 ADD COLUMN `preview_version` int unsigned NOT NULL DEFAULT 0 AFTER `is_pinned`"
            );
        }
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `posts` DROP COLUMN `preview_version`");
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
