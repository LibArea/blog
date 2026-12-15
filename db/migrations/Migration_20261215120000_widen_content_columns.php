<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Тело записи и поисковый текст могут быть больше 64 КБ: лимит редактора —
 * 512 КБ, поэтому TEXT (65535 байт) обрывал сохранение. MEDIUMTEXT держит 16 МБ.
 */
final class Migration_20261215120000_widen_content_columns extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            'ALTER TABLE `posts`
                MODIFY `excerpt` MEDIUMTEXT COLLATE utf8mb4_unicode_ci,
                MODIFY `content_json` MEDIUMTEXT COLLATE utf8mb4_unicode_ci,
                MODIFY `search_text` MEDIUMTEXT COLLATE utf8mb4_unicode_ci'
        );
        $this->addSql(
            'ALTER TABLE `post_revisions`
                MODIFY `excerpt` MEDIUMTEXT COLLATE utf8mb4_unicode_ci,
                MODIFY `content_json` MEDIUMTEXT COLLATE utf8mb4_unicode_ci'
        );
        $this->addSql(
            'ALTER TABLE `post_autosaves`
                MODIFY `excerpt` MEDIUMTEXT COLLATE utf8mb4_unicode_ci,
                MODIFY `content_json` MEDIUMTEXT COLLATE utf8mb4_unicode_ci'
        );
    }

    public function down(): void
    {
        $this->addSql(
            'ALTER TABLE `posts`
                MODIFY `excerpt` TEXT COLLATE utf8mb4_unicode_ci,
                MODIFY `content_json` TEXT COLLATE utf8mb4_unicode_ci,
                MODIFY `search_text` TEXT COLLATE utf8mb4_unicode_ci'
        );
        $this->addSql(
            'ALTER TABLE `post_revisions`
                MODIFY `excerpt` TEXT COLLATE utf8mb4_unicode_ci,
                MODIFY `content_json` TEXT COLLATE utf8mb4_unicode_ci'
        );
        $this->addSql(
            'ALTER TABLE `post_autosaves`
                MODIFY `excerpt` TEXT COLLATE utf8mb4_unicode_ci,
                MODIFY `content_json` TEXT COLLATE utf8mb4_unicode_ci'
        );
    }
}
