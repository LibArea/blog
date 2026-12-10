<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Уведомления на сайте (колокольчик в шапке).
 *
 * Адресные события (ответ на комментарий, комментарий к статье, одобрение)
 * хранятся по строке на получателя. Ролевые события для модераторов и
 * админов агрегируются: одна непрочитанная строка с количеством.
 */
final class Migration_20261210160000_create_notifications extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `notifications` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `user_id` bigint unsigned NOT NULL,
                `type` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
                `actor_id` bigint unsigned DEFAULT NULL,
                `target_type` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `target_id` bigint unsigned DEFAULT NULL,
                `url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
                `data_json` text COLLATE utf8mb4_unicode_ci,
                `read_at` timestamp NULL DEFAULT NULL,
                `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `user_unread` (`user_id`, `read_at`, `id`),
                KEY `user_type_target` (`user_id`, `type`, `target_id`),
                KEY `cleanup` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql('DROP TABLE IF EXISTS `notifications`');
    }
}
