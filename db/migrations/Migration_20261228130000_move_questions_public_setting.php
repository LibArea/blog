<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Публичность вопросов переехала в переопределение типа `types.question.public`.
 *
 * Прежний ключ `questions.public` переносим один раз (если новый уже есть,
 * INSERT IGNORE не перетирает его) и удаляем — чтобы источник был один.
 */
final class Migration_20261228130000_move_questions_public_setting extends StandardMigration
{
    public function up(\PDO $db): void
    {
        $this->addSql(
            "INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`)
             SELECT 'types.question.public', `setting_value`
             FROM `settings` WHERE `setting_key` = 'questions.public'"
        );
        $this->addSql("DELETE FROM `settings` WHERE `setting_key` = 'questions.public'");
    }

    public function down(): void
    {
        $this->addSql(
            "INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`)
             SELECT 'questions.public', `setting_value`
             FROM `settings` WHERE `setting_key` = 'types.question.public'"
        );
        $this->addSql("DELETE FROM `settings` WHERE `setting_key` = 'types.question.public'");
    }
}
