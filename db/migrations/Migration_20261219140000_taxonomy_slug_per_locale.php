<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Slug термина уникален в пределах типа таксономии и языка: переводы
 * категории или тега получают тот же slug, отличаясь языком.
 */
final class Migration_20261219140000_taxonomy_slug_per_locale extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "ALTER TABLE `taxonomies`
                DROP INDEX `slug`,
                ADD UNIQUE KEY `taxonomies_taxonomy_locale_slug` (`taxonomy`, `locale`, `slug`),
                ADD KEY `taxonomies_translation_group` (`translation_group`)"
        );
    }

    public function down(): void
    {
        $this->addSql(
            "ALTER TABLE `taxonomies`
                DROP INDEX `taxonomies_taxonomy_locale_slug`,
                DROP INDEX `taxonomies_translation_group`,
                ADD UNIQUE KEY `slug` (`slug`)"
        );
    }
}
