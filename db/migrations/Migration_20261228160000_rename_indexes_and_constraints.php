<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Финальная чистка имён после переименования posts/post_* в entries/entry_*:
 * индексы и внешние ключи тоже получают имена entry_ и entries_.
 */
final class Migration_20261228160000_rename_indexes_and_constraints extends StandardMigration
{
    /** @var array<string, array<string, string>> таблица => [старый индекс => новый индекс] */
    private const INDEXES = [
        'entries' => [
            'posts_locale' => 'entries_locale',
            'posts_locale_slug' => 'entries_locale_slug',
            'posts_translation_group' => 'entries_translation_group',
        ],
        'comments' => ['post_id' => 'entry_id'],
        'entry_meta' => ['post_key' => 'entry_key'],
        'entry_revisions' => ['post_id' => 'entry_id'],
        'entry_slugs' => ['post_slugs_post_id' => 'entry_slugs_entry_id'],
        'entry_views_daily' => ['post_views_daily_day' => 'entry_views_daily_day'],
        'webmentions' => ['post_id' => 'entry_id'],
    ];

    /**
     * @var array<string, array<string, array{old:string,new:string,column:string,ref_table:string,ref_column:string,on_delete:string,on_update:string}>>
     */
    private const FOREIGN_KEYS = [
        'entry_authors' => [
            'post' => [
                'old' => 'post_authors_post',
                'new' => 'entry_authors_entry',
                'column' => 'entry_id',
                'ref_table' => 'entries',
                'ref_column' => 'id',
                'on_delete' => 'CASCADE',
                'on_update' => 'CASCADE',
            ],
            'user' => [
                'old' => 'post_authors_user',
                'new' => 'entry_authors_user',
                'column' => 'user_id',
                'ref_table' => 'users',
                'ref_column' => 'id',
                'on_delete' => 'CASCADE',
                'on_update' => 'CASCADE',
            ],
        ],
        'entry_autosaves' => [
            'post' => [
                'old' => 'post_autosaves_post_fk',
                'new' => 'entry_autosaves_entry_fk',
                'column' => 'entry_id',
                'ref_table' => 'entries',
                'ref_column' => 'id',
                'on_delete' => 'CASCADE',
                'on_update' => 'CASCADE',
            ],
        ],
        'entry_slugs' => [
            'post' => [
                'old' => 'post_slugs_post_fk',
                'new' => 'entry_slugs_entry_fk',
                'column' => 'entry_id',
                'ref_table' => 'entries',
                'ref_column' => 'id',
                'on_delete' => 'CASCADE',
                'on_update' => 'CASCADE',
            ],
        ],
        'entry_views_daily' => [
            'post' => [
                'old' => 'post_views_daily_post_fk',
                'new' => 'entry_views_daily_entry_fk',
                'column' => 'entry_id',
                'ref_table' => 'entries',
                'ref_column' => 'id',
                'on_delete' => 'CASCADE',
                'on_update' => 'CASCADE',
            ],
        ],
    ];

    public function up(\PDO $db): void
    {
        foreach (self::FOREIGN_KEYS as $table => $keys) {
            foreach ($keys as $fk) {
                $this->addSql('ALTER TABLE `' . $table . '` DROP FOREIGN KEY `' . $fk['old'] . '`');
            }
        }

        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $old => $new) {
                $this->addSql('ALTER TABLE `' . $table . '` RENAME INDEX `' . $old . '` TO `' . $new . '`');
            }
        }

        foreach (self::FOREIGN_KEYS as $table => $keys) {
            foreach ($keys as $fk) {
                $this->addSql(
                    'ALTER TABLE `' . $table . '` ADD CONSTRAINT `' . $fk['new'] . '` FOREIGN KEY (`' . $fk['column'] . '`) '
                    . 'REFERENCES `' . $fk['ref_table'] . '` (`' . $fk['ref_column'] . '`) '
                    . 'ON DELETE ' . $fk['on_delete'] . ' ON UPDATE ' . $fk['on_update']
                );
            }
        }
    }

    public function down(): void
    {
        foreach (self::FOREIGN_KEYS as $table => $keys) {
            foreach ($keys as $fk) {
                $this->addSql('ALTER TABLE `' . $table . '` DROP FOREIGN KEY `' . $fk['new'] . '`');
            }
        }

        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $old => $new) {
                $this->addSql('ALTER TABLE `' . $table . '` RENAME INDEX `' . $new . '` TO `' . $old . '`');
            }
        }

        foreach (self::FOREIGN_KEYS as $table => $keys) {
            foreach ($keys as $fk) {
                $this->addSql(
                    'ALTER TABLE `' . $table . '` ADD CONSTRAINT `' . $fk['old'] . '` FOREIGN KEY (`' . $fk['column'] . '`) '
                    . 'REFERENCES `' . $fk['ref_table'] . '` (`' . $fk['ref_column'] . '`) '
                    . 'ON DELETE ' . $fk['on_delete'] . ' ON UPDATE ' . $fk['on_update']
                );
            }
        }
    }
}
