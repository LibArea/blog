<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Привязка управляемого пункта меню к группе переводов страницы.
 *
 * Пункт, созданный галочкой «Добавить в меню сайта», принадлежит группе
 * `entries.translation_group`: удаление или снятие галки у одного перевода
 * не должно затрагивать чужой ручной пункт с тем же адресом, а пункт группы
 * сохраняется, пока в ней остаются страницы.
 */
final class Migration_20261228190000_menu_item_entry_group extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'menu_items', 'entry_group')) {
            $this->addSql(
                "ALTER TABLE `menu_items`
                 ADD COLUMN `entry_group` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `target`,
                 ADD KEY `entry_group` (`entry_group`)"
            );
        }
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `menu_items` DROP INDEX `entry_group`");
        $this->addSql("ALTER TABLE `menu_items` DROP COLUMN `entry_group`");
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
