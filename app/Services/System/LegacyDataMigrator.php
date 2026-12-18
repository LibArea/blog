<?php

declare(strict_types=1);

namespace App\Services\System;

use PDO;
use Throwable;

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

    /**
     * @return array{moderators_imported:int,moderators_skipped:int,moderators_kept:bool}
     */
    public function run(): array
    {
        return $this->importSectionModerators();
    }

    /**
     * Модераторы разделов: `moderation.section_moderators` (JSON
     * `{"userId": [categoryId, ...]}`) → таблица `section_moderators`.
     *
     * Повреждённая настройка остаётся в settings для ручного восстановления:
     * перенос и удаление ключа выполняются одной транзакцией.
     *
     * @return array{moderators_imported:int,moderators_skipped:int,moderators_kept:bool}
     */
    private function importSectionModerators(): array
    {
        $statement = $this->pdo->query(
            "SELECT `setting_value` FROM `settings`
             WHERE `setting_key` = 'moderation.section_moderators' LIMIT 1"
        );
        if ($statement === false) {
            return ['moderators_imported' => 0, 'moderators_skipped' => 0, 'moderators_kept' => false];
        }

        $legacy = $statement->fetchColumn();
        if ($legacy === false) {
            return ['moderators_imported' => 0, 'moderators_skipped' => 0, 'moderators_kept' => false];
        }

        $data = [];
        if (is_string($legacy) && trim($legacy) !== '') {
            $decoded = json_decode($legacy, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                return ['moderators_imported' => 0, 'moderators_skipped' => 0, 'moderators_kept' => true];
            }

            // Проверяем структуру всего значения до записи: при повреждённом
            // формате не переносим часть данных и не удаляем исходную настройку.
            foreach ($decoded as $categoryIds) {
                if (!is_array($categoryIds)) {
                    return ['moderators_imported' => 0, 'moderators_skipped' => 0, 'moderators_kept' => true];
                }
            }
            $data = $decoded;
        }

        $userExists = $this->pdo->prepare('SELECT 1 FROM `users` WHERE `id` = ? LIMIT 1');
        $categoryExists = $this->pdo->prepare(
            'SELECT 1 FROM `taxonomies` WHERE `id` = ? AND `taxonomy` = ? LIMIT 1'
        );
        $insert = $this->pdo->prepare(
            'INSERT IGNORE INTO `section_moderators` (`user_id`, `category_id`) VALUES (?, ?)'
        );

        $imported = 0;
        $skipped = 0;
        $ownTransaction = !$this->pdo->inTransaction();

        try {
            if ($ownTransaction) {
                $this->pdo->beginTransaction();
            }

            foreach ($data as $userId => $categoryIds) {
                $userId = (int) $userId;
                if ($userId < 1) {
                    $skipped += count($categoryIds);
                    continue;
                }

                $userExists->execute([$userId]);
                if ($userExists->fetchColumn() === false) {
                    $skipped += count($categoryIds);
                    continue;
                }

                foreach ($categoryIds as $categoryId) {
                    $categoryId = (int) $categoryId;
                    if ($categoryId < 1) {
                        $skipped++;
                        continue;
                    }

                    $categoryExists->execute([$categoryId, 'category']);
                    if ($categoryExists->fetchColumn() === false) {
                        $skipped++;
                        continue;
                    }

                    $insert->execute([$userId, $categoryId]);
                    $imported += $insert->rowCount();
                }
            }

            $this->pdo->exec("DELETE FROM `settings` WHERE `setting_key` = 'moderation.section_moderators'");

            if ($ownTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }

        return [
            'moderators_imported' => $imported,
            'moderators_skipped' => $skipped,
            'moderators_kept' => false,
        ];
    }
}
