<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Универсальная привязка закладок: (target_type, target_id).
 *
 * Сейчас используется только тип `post`, но схема готова к другим
 * сущностям (страницы, комментарии, плагины) без новых миграций.
 * Существующие закладки получают target_type = 'post'.
 * Миграция идемпотентна: на чистой установке вторая (эта) миграция
 * ничего не меняет, если таблица уже создана в новом виде.
 */
final class Migration_20261224160000_bookmarks_polymorphic extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql('DO 0');
        if (!$this->hasTable($db, 'user_bookmarks')) {
            return;
        }

        if (!$this->hasColumn($db, 'user_bookmarks', 'target_type')) {
            $this->addSql(
                "ALTER TABLE `user_bookmarks`
                 ADD COLUMN `target_type` varchar(32) NOT NULL DEFAULT 'post' AFTER `user_id`"
            );
        }

        if ($this->hasColumn($db, 'user_bookmarks', 'post_id') && !$this->hasColumn($db, 'user_bookmarks', 'target_id')) {
            $this->addSql(
                "ALTER TABLE `user_bookmarks`
                 CHANGE COLUMN `post_id` `target_id` bigint unsigned NOT NULL"
            );
        }

        if (!$this->indexHasColumn($db, 'user_bookmarks', 'user_bookmarks_unique', 'target_type')) {
            if ($this->hasIndex($db, 'user_bookmarks', 'user_bookmarks_unique')) {
                $this->addSql("ALTER TABLE `user_bookmarks` DROP INDEX `user_bookmarks_unique`");
            }
            $this->addSql(
                "ALTER TABLE `user_bookmarks`
                 ADD UNIQUE KEY `user_bookmarks_unique` (`user_id`, `target_type`, `target_id`)"
            );
        }

        if ($this->hasIndex($db, 'user_bookmarks', 'user_bookmarks_post')) {
            $this->addSql("ALTER TABLE `user_bookmarks` DROP INDEX `user_bookmarks_post`");
        }

        if (!$this->hasIndex($db, 'user_bookmarks', 'user_bookmarks_target')) {
            $this->addSql(
                "ALTER TABLE `user_bookmarks`
                 ADD KEY `user_bookmarks_target` (`target_type`, `target_id`)"
            );
        }
    }

    public function down(): void
    {
        // Обратный перевод к схеме с `post_id`: тип цели в ней не хранится,
        // а после его удаления могут появиться совпадающие (user_id, post_id)
        // у закладок на разные сущности с одинаковым id. Сначала убираем
        // непредставимые типы и лишние дубликаты — до снятия индексов и
        // возврата уникального ключа.
        $this->addSql("DELETE FROM `user_bookmarks` WHERE `target_type` NOT IN ('post', 'entry')");
        $this->addSql(
            "DELETE b1 FROM `user_bookmarks` b1
               JOIN `user_bookmarks` b2
                 ON b1.`user_id` = b2.`user_id`
                AND b1.`target_id` = b2.`target_id`
                AND b1.`id` > b2.`id`"
        );
        $this->addSql("ALTER TABLE `user_bookmarks` DROP INDEX `user_bookmarks_target`");
        $this->addSql("ALTER TABLE `user_bookmarks` DROP INDEX `user_bookmarks_unique`");
        $this->addSql("ALTER TABLE `user_bookmarks` CHANGE COLUMN `target_id` `post_id` bigint unsigned NOT NULL");
        $this->addSql("ALTER TABLE `user_bookmarks` DROP COLUMN `target_type`");
        $this->addSql("ALTER TABLE `user_bookmarks` ADD UNIQUE KEY `user_bookmarks_unique` (`user_id`, `post_id`)");
        $this->addSql("ALTER TABLE `user_bookmarks` ADD KEY `user_bookmarks_post` (`post_id`)");
    }

    private function hasTable(\PDO $db, string $table): bool
    {
        $statement = $db->prepare(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = ?"
        );
        $statement->execute([$table]);

        return (int) $statement->fetchColumn() > 0;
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

    private function hasIndex(\PDO $db, string $table, string $index): bool
    {
        $statement = $db->prepare(
            "SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?"
        );
        $statement->execute([$table, $index]);

        return (int) $statement->fetchColumn() > 0;
    }

    private function indexHasColumn(\PDO $db, string $table, string $index, string $column): bool
    {
        $statement = $db->prepare(
            "SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? AND column_name = ?"
        );
        $statement->execute([$table, $index, $column]);

        return (int) $statement->fetchColumn() > 0;
    }
}
