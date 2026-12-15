<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Черновик автосохранения — свой у каждого редактора записи.
 *
 * Раньше ключом был только post_id, и соавторы перезаписывали черновик
 * друг друга. Старые записи без автора получают user_id = 0.
 */
final class Migration_20261215140000_post_autosaves_per_user extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql('UPDATE `post_autosaves` SET `user_id` = 0 WHERE `user_id` IS NULL');
        $this->addSql(
            'ALTER TABLE `post_autosaves`
                DROP PRIMARY KEY,
                MODIFY `user_id` int unsigned NOT NULL DEFAULT 0,
                ADD PRIMARY KEY (`post_id`, `user_id`)'
        );
    }

    public function down(): void
    {
        $this->addSql(
            'ALTER TABLE `post_autosaves`
                DROP PRIMARY KEY,
                MODIFY `user_id` int unsigned DEFAULT NULL,
                ADD PRIMARY KEY (`post_id`)'
        );
    }
}
