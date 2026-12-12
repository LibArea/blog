<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Произвольные метаданные записи для плагинов.
 *
 * Плагин не может добавлять свои колонки в `posts`: миграции плагина живут
 * отдельно, а ядро о них не знает. Таблица «ключ — значение» решает задачу
 * без правки схемы ядра: плагин хранит по строке на ключ и читает их
 * через PostMeta::get()/all().
 *
 * Значение хранится в JSON: строка, число, массив, объект. Ключ ограничен
 * латиницей, цифрами, дефисом и подчёркиванием — так его можно безопасно
 * передать в шаблон через Twig-функцию post_meta().
 */
final class Migration_20261211120000_create_post_meta extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS `post_meta` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `post_id` bigint unsigned NOT NULL,
                `meta_key` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
                `meta_value` text COLLATE utf8mb4_unicode_ci,
                `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `post_key` (`post_id`, `meta_key`),
                KEY `meta_key` (`meta_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->addSql('DROP TABLE IF EXISTS `post_meta`');
    }
}
