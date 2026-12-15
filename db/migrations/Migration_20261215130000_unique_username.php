<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Логин уникален: на него ссылается публичный адрес автора.
 *
 * Перед добавлением индекса дубликаты получают суффикс -{id}, пустые логины
 * заменяются на user-{id}. Всё выполняется SQL-ом: phphleb/migration собирает
 * запросы из up() и применяет их только после обхода всех файлов.
 */
final class Migration_20261215130000_unique_username extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "UPDATE `users`
                SET `username` = CONCAT('user-', `id`)
              WHERE `username` IS NULL OR TRIM(`username`) = ''"
        );

        $this->addSql(
            "UPDATE `users` u
              JOIN (
                  SELECT `id`
                    FROM (
                        SELECT `id`, ROW_NUMBER() OVER (PARTITION BY LOWER(`username`) ORDER BY `id`) AS `rn`
                          FROM `users`
                         WHERE `username` IS NOT NULL AND `username` <> ''
                    ) ranked
                   WHERE ranked.`rn` > 1
              ) duplicates ON duplicates.`id` = u.`id`
                SET u.`username` = CONCAT(LEFT(u.`username`, 90), '-', u.`id`)"
        );

        $this->addSql('ALTER TABLE `users` ADD UNIQUE KEY `username` (`username`)');
    }

    public function down(): void
    {
        $this->addSql('ALTER TABLE `users` DROP INDEX `username`');
    }
}
