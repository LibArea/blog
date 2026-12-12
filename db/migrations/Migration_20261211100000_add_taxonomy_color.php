<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * taxonomies.color — ключ палитры для ссылки на категорию («green», «blue», …).
 * Пустое значение означает цвет темы по умолчанию. В базе хранится ключ, а не
 * hex: палитра живёт в CSS темы, и тёмная тема задаёт свои оттенки.
 */
final class Migration_20261211100000_add_taxonomy_color extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'taxonomies', 'color')) {
            $this->addSql(
                "ALTER TABLE `taxonomies`
                 ADD COLUMN `color` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `seo_description`"
            );
        }
    }

    public function down(): void
    {
        $this->addSql('ALTER TABLE `taxonomies` DROP COLUMN `color`');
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
