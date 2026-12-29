<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Реакции на посты и комментарии.
 *
 * Одна реакция на посетителя для каждой цели: повторное нажатие снимает её,
 * другой вид — заменяет. Колонка `kind` заранее поддерживает реакции-эмодзи.
 */
final class Reaction
{
    private const TABLE = 'reactions';

    public const TYPES = ['post', 'entry', 'comment'];

    /** Канонический тип цели: старый post считается алиасом entry. */
    public static function normalizeType(string $type): string
    {
        $type = strtolower(trim($type));

        return $type === 'post' ? 'entry' : $type;
    }

    public const KINDS = ['like', 'heart', 'fire', 'laugh', 'wow', 'sad'];

    public const ACTION_ADDED = 'added';

    public const ACTION_REMOVED = 'removed';

    public const ACTION_CHANGED = 'changed';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Переключить реакцию.
     *
     * Чтение и запись идут в одной транзакции под блокировкой строки цели:
     * одновременные нажатия одного посетителя выполняются по очереди, и
     * событие (добавлено/изменено/снято) всегда отражает реальный переход.
     *
     * @return array{active:bool,kind:string,counts:array<string,int>,action:string,previous_kind:?string}
     */
    public function toggle(string $type, int $targetId, string $actorKey, ?int $userId, string $kind): array
    {
        $type = self::normalizeType($type);
        $db = $this->db;

        return $db->transaction(function () use ($type, $targetId, $actorKey, $userId, $kind, $db): array {
            // Сериализуем переключения для одной цели на уровне её строки.
            if ($type === 'entry') {
                $db->run('SELECT `id` FROM `entries` WHERE `id` = ? FOR UPDATE', [$targetId])->fetch();
            } elseif ($type === 'comment') {
                $db->run('SELECT `id` FROM `comments` WHERE `id` = ? FOR UPDATE', [$targetId])->fetch();
            }

            $existing = $db->run(
                "SELECT `id`, `kind` FROM `" . self::TABLE . "`
                 WHERE `target_type` = ? AND `target_id` = ? AND `actor_key` = ? LIMIT 1 FOR UPDATE",
                [$type, $targetId, $actorKey]
            )->fetch();

            $previousKind = null;

            if (is_array($existing) && $existing !== []) {
                $previousKind = (string) $existing['kind'];

                if ($previousKind === $kind) {
                    $db->run(
                        "DELETE FROM `" . self::TABLE . "` WHERE `id` = ?",
                        [(int) $existing['id']]
                    );
                    $active = false;
                    $action = self::ACTION_REMOVED;
                } else {
                    $db->run(
                        "UPDATE `" . self::TABLE . "` SET `kind` = ?, `user_id` = ?, `created_at` = NOW() WHERE `id` = ?",
                        [$kind, $userId, (int) $existing['id']]
                    );
                    $active = true;
                    $action = self::ACTION_CHANGED;
                }
            } else {
                $db->run(
                    "INSERT INTO `" . self::TABLE . "` (`target_type`, `target_id`, `user_id`, `actor_key`, `kind`, `created_at`)
                     VALUES (?, ?, ?, ?, ?, NOW())",
                    [$type, $targetId, $userId, $actorKey, $kind]
                );
                $active = true;
                $action = self::ACTION_ADDED;
            }

            return [
                'active' => $active,
                'kind' => $kind,
                'counts' => $this->countsForTarget($type, $targetId),
                'action' => $action,
                'previous_kind' => $previousKind,
            ];
        });
    }

    /**
     * Счётчики по видам для одной цели.
     *
     * @return array<string, int>
     */
    public function countsForTarget(string $type, int $targetId): array
    {
        $type = self::normalizeType($type);
        $rows = $this->db->run(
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
    public function countsForTargets(string $type, array $targetIds): array
    {
        $type = self::normalizeType($type);
        $targetIds = array_values(array_unique(array_filter(array_map('intval', $targetIds))));
        if ($targetIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($targetIds), '?'));
        $rows = $this->db->run(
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
    public function actorKind(string $type, int $targetId, string $actorKey): ?string
    {
        $type = self::normalizeType($type);
        $row = $this->db->run(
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
    public function actorKindsFor(string $type, array $targetIds, string $actorKey): array
    {
        $type = self::normalizeType($type);
        $targetIds = array_values(array_unique(array_filter(array_map('intval', $targetIds))));
        if ($targetIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($targetIds), '?'));
        $rows = $this->db->run(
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
    public function clearFor(string $type, int $targetId): void
    {
        $type = self::normalizeType($type);
        $this->db->run(
            "DELETE FROM `" . self::TABLE . "` WHERE `target_type` = ? AND `target_id` = ?",
            [$type, $targetId]
        );
    }

    /** Удалить реакции для набора целей.
     * @param array<int, int> $targetIds */
    public function clearForMany(string $type, array $targetIds): void
    {
        $type = self::normalizeType($type);
        $targetIds = array_values(array_unique(array_filter(array_map('intval', $targetIds))));
        if ($targetIds === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($targetIds), '?'));
        $this->db->run(
            "DELETE FROM `" . self::TABLE . "` WHERE `target_type` = ? AND `target_id` IN ($placeholders)",
            array_merge([$type], $targetIds)
        );
    }
}
