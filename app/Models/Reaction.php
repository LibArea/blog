<?php

declare(strict_types=1);

namespace App\Models;

use Hleb\Base\Model;
use Hleb\Static\DB;

/**
 * Реакции на посты и комментарии.
 *
 * Одна реакция на посетителя для каждой цели: повторное нажатие снимает её,
 * другой вид — заменяет. Колонка `kind` заранее поддерживает реакции-эмодзи.
 */
final class Reaction extends Model
{
    private const TABLE = 'reactions';

    public const TYPES = ['post', 'comment'];

    public const KINDS = ['like', 'heart', 'fire', 'laugh', 'wow', 'sad'];

    /**
     * Переключить реакцию.
     *
     * @return array{active:bool,kind:string,counts:array<string,int>}
     */
    public static function toggle(string $type, int $targetId, string $actorKey, ?int $userId, string $kind): array
    {
        $existing = DB::run(
            "SELECT `id`, `kind` FROM `" . self::TABLE . "`
             WHERE `target_type` = ? AND `target_id` = ? AND `actor_key` = ? LIMIT 1",
            [$type, $targetId, $actorKey]
        )->fetch();

        if (is_array($existing) && $existing !== []) {
            if ((string) $existing['kind'] === $kind) {
                DB::run("DELETE FROM `" . self::TABLE . "` WHERE `id` = ?", [(int) $existing['id']]);
                $active = false;
            } else {
                DB::run(
                    "UPDATE `" . self::TABLE . "` SET `kind` = ?, `user_id` = ?, `created_at` = NOW() WHERE `id` = ?",
                    [$kind, $userId, (int) $existing['id']]
                );
                $active = true;
            }
        } else {
            DB::run(
                "INSERT INTO `" . self::TABLE . "` (`target_type`, `target_id`, `user_id`, `actor_key`, `kind`, `created_at`)
                 VALUES (?, ?, ?, ?, ?, NOW())",
                [$type, $targetId, $userId, $actorKey, $kind]
            );
            $active = true;
        }

        return ['active' => $active, 'kind' => $kind, 'counts' => self::countsForTarget($type, $targetId)];
    }

    /**
     * Счётчики по видам для одной цели.
     *
     * @return array<string, int>
     */
    public static function countsForTarget(string $type, int $targetId): array
    {
        $rows = DB::run(
            "SELECT `kind`, COUNT(*) AS `cnt` FROM `" . self::TABLE . "`
             WHERE `target_type` = ? AND `target_id` = ?
             GROUP BY `kind`",
            [$type, $targetId]
        )->fetchAll();

        $out = [];
        foreach (self::KINDS as $kind) {
            $out[$kind] = 0;
        }
        foreach ((array) $rows as $row) {
            $out[(string) $row['kind']] = (int) $row['cnt'];
        }

        return $out;
    }

    /**
     * Счётчики для набора целей: [id => [kind => count]].
     *
     * @param array<int, int> $targetIds
     * @return array<int, array<string, int>>
     */
    public static function countsForTargets(string $type, array $targetIds): array
    {
        $targetIds = array_values(array_unique(array_filter(array_map('intval', $targetIds))));
        if ($targetIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($targetIds), '?'));
        $rows = DB::run(
            "SELECT `target_id`, `kind`, COUNT(*) AS `cnt`
             FROM `" . self::TABLE . "`
             WHERE `target_type` = ? AND `target_id` IN ($placeholders)
             GROUP BY `target_id`, `kind`",
            array_merge([$type], $targetIds)
        )->fetchAll();

        $out = [];
        foreach ($targetIds as $id) {
            $out[$id] = array_fill_keys(self::KINDS, 0);
        }
        foreach ((array) $rows as $row) {
            $out[(int) $row['target_id']][(string) $row['kind']] = (int) $row['cnt'];
        }

        return $out;
    }

    /** Текущая реакция посетителя на цель (или null). */
    public static function actorKind(string $type, int $targetId, string $actorKey): ?string
    {
        $row = DB::run(
            "SELECT `kind` FROM `" . self::TABLE . "`
             WHERE `target_type` = ? AND `target_id` = ? AND `actor_key` = ? LIMIT 1",
            [$type, $targetId, $actorKey]
        )->fetch();

        return is_array($row) && !empty($row['kind']) ? (string) $row['kind'] : null;
    }

    /**
     * Реакции посетителя для набора целей: [id => kind].
     *
     * @param array<int, int> $targetIds
     * @return array<int, string>
     */
    public static function actorKindsFor(string $type, array $targetIds, string $actorKey): array
    {
        $targetIds = array_values(array_unique(array_filter(array_map('intval', $targetIds))));
        if ($targetIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($targetIds), '?'));
        $rows = DB::run(
            "SELECT `target_id`, `kind` FROM `" . self::TABLE . "`
             WHERE `target_type` = ? AND `actor_key` = ? AND `target_id` IN ($placeholders)",
            array_merge([$type, $actorKey], $targetIds)
        )->fetchAll();

        $out = [];
        foreach ((array) $rows as $row) {
            $out[(int) $row['target_id']] = (string) $row['kind'];
        }

        return $out;
    }

    /** Удалить реакции цели (при окончательном удалении поста или комментария). */
    public static function clearFor(string $type, int $targetId): void
    {
        DB::run(
            "DELETE FROM `" . self::TABLE . "` WHERE `target_type` = ? AND `target_id` = ?",
            [$type, $targetId]
        );
    }

    /** Удалить реакции для набора целей.
     * @param array<int, int> $targetIds */
    public static function clearForMany(string $type, array $targetIds): void
    {
        $targetIds = array_values(array_unique(array_filter(array_map('intval', $targetIds))));
        if ($targetIds === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($targetIds), '?'));
        DB::run(
            "DELETE FROM `" . self::TABLE . "` WHERE `target_type` = ? AND `target_id` IN ($placeholders)",
            array_merge([$type], $targetIds)
        );
    }
}
