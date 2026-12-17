<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Видимость записей: public, unlisted, members, private, password.
 */
final class Migration_20261217090000_post_visibility extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "ALTER TABLE `posts`
                ADD COLUMN `visibility` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'public' AFTER `status`,
                ADD COLUMN `password_hash` varchar(255) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL AFTER `visibility`,
                ADD KEY `visibility_status` (`visibility`, `status`)"
        );
    }

    public function down(): void
    {
        $this->addSql("ALTER TABLE `posts` DROP KEY `visibility_status`, DROP COLUMN `password_hash`, DROP COLUMN `visibility`");
    }
}
