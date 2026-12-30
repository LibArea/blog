<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Удаление legacy-таблицы подписок плагина feeds.
 *
 * Подписки переехали в ядровую таблицу `subscriptions`. Если старая таблица
 * ещё существует на установленном сайте, переносим из неё записи и удаляем её.
 * На чистой установке таблицы нет — миграция ничего не делает.
 */
final class Migration_20261230130000_drop_author_subscriptions extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if (!$this->hasTable($db, 'author_subscriptions')) {
            $this->addSql('DO 0');
            return;
        }

        $this->addSql(
            "INSERT IGNORE INTO `subscriptions` (`user_id`, `target_type`, `target_id`, `created_at`)
             SELECT `user_id`, 'author', `author_id`, `created_at`
             FROM `author_subscriptions`"
        );
        $this->addSql('DROP TABLE `author_subscriptions`');
    }

    public function down(): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `author_subscriptions` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `author_id` int unsigned NOT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `author_subscriptions_unique` (`user_id`, `author_id`),
                KEY `author_subscriptions_author` (`author_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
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
}
