<?php

declare(strict_types=1);

namespace App\Services\System;

use PDO;

/**
 * Перенос устаревших данных, который нельзя выполнить SQL-миграцией.
 *
 * Библиотека миграций сначала собирает SQL всех миграций и только потом
 * выполняет их, поэтому запросы к таблицам внутри up() видят старую схему.
 * Такие шаги выполняются установщиком после SQL-миграций и должны быть
 * идемпотентными: повторный запуск ничего не ломает и не дублирует данные.
 */
final class LegacyDataMigrator
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function run(): void
    {
        $this->importSectionModerators();
    }

    /**
     * Модераторы разделов: `moderation.section_moderators` (JSON
     * `{"userId": [categoryId, ...]}`) → таблица `section_moderators`.
     */
    private function importSectionModerators(): void
    {
        $statement = $this->pdo->query(
            "SELECT `setting_value` FROM `settings`
             WHERE `setting_key` = 'moderation.section_moderators' LIMIT 1"
        );
        if ($statement === false) {
            return;
        }

        $legacy = $statement->fetchColumn();
        if ($legacy === false) {
            return;
        }

        if (is_string($legacy) && $legacy !== '') {
            $data = json_decode($legacy, true);
            $userExists = $this->pdo->prepare('SELECT 1 FROM `users` WHERE `id` = ? LIMIT 1');
            $categoryExists = $this->pdo->prepare(
                'SELECT 1 FROM `taxonomies` WHERE `id` = ? AND `taxonomy` = ? LIMIT 1'
            );
            $insert = $this->pdo->prepare(
                'INSERT IGNORE INTO `section_moderators` (`user_id`, `category_id`) VALUES (?, ?)'
            );

            if (is_array($data) && $userExists !== false && $categoryExists !== false && $insert !== false) {
                foreach ($data as $userId => $categoryIds) {
                    $userId = (int) $userId;
                    if ($userId < 1 || !is_array($categoryIds)) {
                        continue;
                    }

                    $userExists->execute([$userId]);
                    if ($userExists->fetchColumn() === false) {
                        continue;
                    }

                    foreach ($categoryIds as $categoryId) {
                        $categoryId = (int) $categoryId;
                        if ($categoryId < 1) {
                            continue;
                        }

                        $categoryExists->execute([$categoryId, 'category']);
                        if ($categoryExists->fetchColumn() === false) {
                            continue;
                        }

                        $insert->execute([$userId, $categoryId]);
                    }
                }
            }
        }

        $this->pdo->exec("DELETE FROM `settings` WHERE `setting_key` = 'moderation.section_moderators'");
    }
}
