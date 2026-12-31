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
     * Перенести старые ключи серий из entry_meta в таблицы плагина.
     *
     * Повторный запуск безопасен: уже существующие связи entry_series
     * сохраняются, а старые метаданные остаются как резервная копия.
     */
    public function importSeriesMeta(): int
    {
        if (!$this->tableExists('entry_meta')
            || !$this->tableExists('series')
            || !$this->tableExists('entry_series')
        ) {
            return 0;
        }

        $statement = $this->pdo->query(
            "SELECT `entry_id`, `meta_key`, `meta_value`
             FROM `entry_meta`
             WHERE `meta_key` IN ('series_slug', 'series_title', 'series_order')
             ORDER BY `entry_id` ASC"
        );
        if ($statement === false) {
            return 0;
        }

        $byEntry = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $entryId = (int) ($row['entry_id'] ?? 0);
            $key = (string) ($row['meta_key'] ?? '');
            if ($entryId < 1 || !in_array($key, ['series_slug', 'series_title', 'series_order'], true)) {
                continue;
            }
            $byEntry[$entryId][$key] = $this->decodeMetaValue((string) ($row['meta_value'] ?? ''));
        }
        if ($byEntry === []) {
            return 0;
        }

        $linkExists = $this->pdo->prepare('SELECT 1 FROM `entry_series` WHERE `entry_id` = ? LIMIT 1');
        $seriesBySlug = $this->pdo->prepare('SELECT `id` FROM `series` WHERE `slug` = ? LIMIT 1');
        $postAuthor = $this->pdo->prepare('SELECT `author_id` FROM `entries` WHERE `id` = ? LIMIT 1');
        $insertSeries = $this->pdo->prepare(
            'INSERT INTO `series` (`slug`, `title`, `owner_id`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, NOW(), NOW())'
        );
        $insertLink = $this->pdo->prepare(
            'INSERT IGNORE INTO `entry_series` (`entry_id`, `series_id`, `position`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, NOW(), NOW())'
        );

        $imported = 0;
        $ownTransaction = !$this->pdo->inTransaction();
        try {
            if ($ownTransaction) {
                $this->pdo->beginTransaction();
            }

            foreach ($byEntry as $entryId => $meta) {
                $slug = trim((string) ($meta['series_slug'] ?? ''));
                if ($slug === '') {
                    continue;
                }
                $linkExists->execute([$entryId]);
                if ($linkExists->fetchColumn() !== false) {
                    continue;
                }

                $seriesBySlug->execute([$slug]);
                $seriesId = (int) $seriesBySlug->fetchColumn();
                if ($seriesId < 1) {
                    $postAuthor->execute([$entryId]);
                    $ownerId = max(0, (int) $postAuthor->fetchColumn());
                    $title = trim((string) ($meta['series_title'] ?? ''));
                    if ($title === '') {
                        $title = $slug;
                    }
                    $insertSeries->execute([$slug, $title, $ownerId]);
                    $seriesId = (int) $this->pdo->lastInsertId();
                }
                if ($seriesId < 1) {
                    continue;
                }

                $position = max(1, (int) ($meta['series_order'] ?? 1));
                $insertLink->execute([$entryId, $seriesId, $position]);
                $imported += $insertLink->rowCount();
            }

            if ($ownTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $imported;
    }

    private function decodeMetaValue(string $raw): string
    {
        $decoded = json_decode($raw, true);
        if (is_string($decoded) || is_int($decoded) || is_float($decoded)) {
            return trim((string) $decoded);
        }

        return trim($raw);
    }

    private function tableExists(string $table): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $statement->execute([$table]);

        return (int) $statement->fetchColumn() > 0;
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
