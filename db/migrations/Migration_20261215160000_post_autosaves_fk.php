<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Черновик автосохранения принадлежит записи: удалённая запись уносит
 * свои черновики (раньше внешнего ключа не было).
 */
final class Migration_20261215160000_post_autosaves_fk extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql('DELETE FROM `post_autosaves` WHERE `post_id` NOT IN (SELECT `id` FROM `posts`)');
        $this->addSql(
            'ALTER TABLE `post_autosaves`
                ADD CONSTRAINT `post_autosaves_post_fk` FOREIGN KEY (`post_id`)
                    REFERENCES `posts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE'
        );
    }

    public function down(): void
    {
        $this->addSql('ALTER TABLE `post_autosaves` DROP FOREIGN KEY `post_autosaves_post_fk`');
    }
}
