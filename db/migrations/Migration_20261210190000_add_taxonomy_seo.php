<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * taxonomies.seo_title / seo_description — переопределение title и meta description
 * для страниц категорий и тегов. Пустые значения означают «собрать автоматически».
 */
final class Migration_20261210190000_add_taxonomy_seo extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'taxonomies', 'seo_title')) {
            $this->addSql(
                "ALTER TABLE `taxonomies`
                 ADD COLUMN `seo_title` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `description`"
            );
        }

        if (!$this->hasColumn($db, 'taxonomies', 'seo_description')) {
            $this->addSql(
                "ALTER TABLE `taxonomies`
                 ADD COLUMN `seo_description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `seo_title`"
            );
        }
    }

    public function down(): void
    {
        $this->addSql('ALTER TABLE `taxonomies` DROP COLUMN `seo_title`, DROP COLUMN `seo_description`');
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
