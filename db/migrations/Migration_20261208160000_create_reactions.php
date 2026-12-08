<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Реакции на посты и комментарии.
 *
 * `target_type` + `target_id` — полиморфная цель: сейчас post и comment.
 * `kind` хранит вид реакции (like, heart, fire, …), поэтому переключение
 * «лайки ↔ реакции» не требует изменения схемы.
 */
final class Migration_20261208160000_create_reactions extends StandardMigration
{
    public function up(\PDO $db): void
    {
        if ($this->hasTable($db, 'reactions')) {
            return;
        }

        $this->addSql(
            "CREATE TABLE `reactions` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `target_type` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
                `target_id` bigint unsigned NOT NULL,
                `user_id` int unsigned DEFAULT NULL,
                `actor_key` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
                `kind` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'like',
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_actor` (`target_type`, `target_id`, `actor_key`),
                KEY `target_kind` (`target_type`, `target_id`, `kind`),
                CONSTRAINT `reactions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql("DROP TABLE IF EXISTS `reactions`");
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
