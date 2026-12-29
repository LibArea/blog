<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Переименование хранилища записей: posts/post_* -> entries/entry_*.
 *
 * SQL выполняется раннером после всех up(), поэтому проверки существования
 * таблиц здесь недопустимы: на чистой установке они увидят пустую БД.
 */
final class Migration_20261228150000_rename_posts_to_entries extends StandardMigration
{
    /** @var array<string, string> */
    private const TABLES = [
        'posts' => 'entries',
        'post_meta' => 'entry_meta',
        'post_authors' => 'entry_authors',
        'post_slugs' => 'entry_slugs',
        'post_revisions' => 'entry_revisions',
        'post_autosaves' => 'entry_autosaves',
        'post_views_daily' => 'entry_views_daily',
    ];

    /** @var array<string, string> */
    private const COLUMNS = [
        'comments' => 'bigint unsigned NOT NULL',
        'entry_meta' => 'bigint unsigned NOT NULL',
        'entry_authors' => 'bigint unsigned NOT NULL',
        'entry_slugs' => 'bigint unsigned NOT NULL',
        'entry_revisions' => 'bigint unsigned NOT NULL',
        'entry_autosaves' => 'bigint unsigned NOT NULL',
        'entry_views_daily' => 'bigint unsigned NOT NULL',
        'term_relationships' => 'bigint unsigned NOT NULL',
        'webmentions' => 'bigint unsigned DEFAULT NULL',
    ];

    public function up(\PDO $db): void
    {
        $parts = [];
        foreach (self::TABLES as $from => $to) {
            $parts[] = '`' . $from . '` TO `' . $to . '`';
        }
        $this->addSql('RENAME TABLE ' . implode(', ', $parts));

        foreach (self::COLUMNS as $table => $definition) {
            $this->addSql('ALTER TABLE `' . $table . '` CHANGE COLUMN `post_id` `entry_id` ' . $definition);
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $definition) {
            $this->addSql('ALTER TABLE `' . $table . '` CHANGE COLUMN `entry_id` `post_id` ' . $definition);
        }

        $parts = [];
        foreach (self::TABLES as $from => $to) {
            $parts[] = '`' . $to . '` TO `' . $from . '`';
        }
        $this->addSql('RENAME TABLE ' . implode(', ', $parts));
    }
}
