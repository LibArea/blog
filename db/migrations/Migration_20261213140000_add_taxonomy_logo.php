<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * taxonomies.logo_path — картинка-логотип категории.
 *
 * Путь относительный, как у media.path: uploads/taxonomies/... .
 */
final class Migration_20261213140000_add_taxonomy_logo extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasColumn($db, 'taxonomies', 'logo_path')) {
            $this->addSql(
                "ALTER TABLE `taxonomies`
                 ADD COLUMN `logo_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `color`"
            );
        }
    }

    public function down(): void
    {
        $this->addSql('ALTER TABLE `taxonomies` DROP COLUMN `logo_path`');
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
