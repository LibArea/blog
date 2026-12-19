<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Подготовка контента к переводу: язык записи/термина и группа переводов.
 *
 * Текущие записи и термины считаются русскоязычными — DEFAULT 'ru' сохраняет
 * их поведение. future-код будет явно писать locale из ContentLocale, а
 * translation_group свяжет равноправные переводы одной сущности (не parent_id).
 */
final class Migration_20261219120000_add_content_locale extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "ALTER TABLE `posts`
                ADD COLUMN `locale` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ru' AFTER `type`,
                ADD COLUMN `translation_group` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `locale`,
                ADD KEY `posts_locale` (`locale`, `status`, `published_at`),
                ADD KEY `posts_translation_group` (`translation_group`)"
        );

        $this->addSql(
            "ALTER TABLE `taxonomies`
                ADD COLUMN `locale` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ru' AFTER `taxonomy`,
                ADD COLUMN `translation_group` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `locale`,
                ADD KEY `taxonomies_locale` (`locale`)"
        );
    }

    public function down(): void
    {
        $this->addSql(
            "ALTER TABLE `posts`
                DROP INDEX `posts_locale`,
                DROP INDEX `posts_translation_group`,
                DROP COLUMN `translation_group`,
                DROP COLUMN `locale`"
        );

        $this->addSql(
            "ALTER TABLE `taxonomies`
                DROP INDEX `taxonomies_locale`,
                DROP COLUMN `translation_group`,
                DROP COLUMN `locale`"
        );
    }
}
