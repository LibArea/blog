<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Номер версии записи для защиты от перезаписи из открытых вкладок:
 * сохранение с устаревшим version не проходит.
 */
final class Migration_20261215150000_post_version extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql('ALTER TABLE `posts` ADD COLUMN `version` int unsigned NOT NULL DEFAULT 1 AFTER `updated_at`');
    }

    public function down(): void
    {
        $this->addSql('ALTER TABLE `posts` DROP COLUMN `version`');
    }
}
