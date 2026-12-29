<?php

declare(strict_types=1);

namespace Plugins\Karma;

use App\Models\Reaction;
use App\Models\Db;

/**
 * Начисление и списание кармы авторам за реакции.
 *
 * Карма — сумма баллов за реакции на записи и комментарии автора. Одна реакция
 * одного читателя учитывается один раз; смена вида реакции при одинаковом весе
 * карму не меняет. Собственные реакции автора на свой контент не считаются.
 */
final class KarmaService
{
    /** @var array<int, int> Кэш значений на время запроса. */
    private array $scores = [];

    /**
     * Изменение кармы для события реакции.
     *
     * @param string $action added|removed|changed
     */
    public static function delta(string $action, bool $active, int $weight): int
    {
        $weight = max(1, $weight);

        if ($action === Reaction::ACTION_CHANGED) {
            return 0;
        }

        if ($action === Reaction::ACTION_REMOVED || !$active) {
            return -$weight;
        }

        return $weight;
    }

    /**
     * Применить событие реакции и вернуть автора с изменением кармы.
     *
     * @param string $action added|removed|changed
     * @return array{user_id:int, delta:int}|null null, если карма не изменилась
     */
    public function apply(
        string $type,
        int $targetId,
        string $kind,
        bool $active,
        ?int $userId,
        string $actorKey,
        string $action,
        ?string $previousKind,
        int $weight
    ): ?array {
        $type = Reaction::normalizeType($type);
        if (!in_array($type, Reaction::TYPES, true) || $targetId < 1) {
            return null;
        }

        if (!in_array($action, [Reaction::ACTION_ADDED, Reaction::ACTION_REMOVED, Reaction::ACTION_CHANGED], true)) {
            return null;
        }

        $delta = self::delta($action, $active, $weight);
        if ($delta === 0) {
            return null;
        }

        $authorId = $this->authorIdFor($type, $targetId);
        if ($authorId === null) {
            return null;
        }

        if ($userId !== null && $userId === $authorId) {
            return null;
        }

        $applied = Db::transaction(static function () use (
            $authorId,
            $type,
            $targetId,
            $kind,
            $actorKey,
            $action,
            $delta
        ): int {
            $effective = $delta;

            if ($action === Reaction::ACTION_REMOVED || !in_array($action, [Reaction::ACTION_ADDED, Reaction::ACTION_CHANGED], true)) {
                // Снимаем ровно ту сумму, которая была начислена при добавлении:
                // вес настройки мог измениться между нажатиями.
                $active = (int) Db::run(
                    "SELECT COALESCE(SUM(`delta`), 0) FROM `karma_log`
                     WHERE `user_id` = ? AND `target_type` = ? AND `target_id` = ? AND `actor_key` = ?",
                    [$authorId, $type, $targetId, $actorKey]
                )->fetchColumn();
                if ($active <= 0) {
                    return 0;
                }
                $effective = -$active;
            }

            Db::run(
                "INSERT INTO `karma_log`
                    (`user_id`, `target_type`, `target_id`, `actor_key`, `kind`, `action`, `delta`, `created_at`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NOW())",
                [$authorId, $type, $targetId, $actorKey, $kind, $action, $effective]
            );

            Db::run(
                "INSERT INTO `user_karma` (`user_id`, `score`, `updated_at`)
                 VALUES (?, ?, NOW())
                 ON DUPLICATE KEY UPDATE `score` = `score` + VALUES(`score`), `updated_at` = NOW()",
                [$authorId, $effective]
            );

            return $effective;
        });

        if ($applied === 0) {
            return null;
        }

        if (array_key_exists($authorId, $this->scores)) {
            $this->scores[$authorId] += $applied;
        }

        return ['user_id' => $authorId, 'delta' => $applied];
    }

    /** Текущая карма пользователя (0, если записей ещё нет). */
    public function scoreFor(int $userId): int
    {
        if ($userId < 1) {
            return 0;
        }

        if (!array_key_exists($userId, $this->scores)) {
            $value = Db::run(
                "SELECT `score` FROM `user_karma` WHERE `user_id` = ? LIMIT 1",
                [$userId]
            )->fetchColumn();

            $this->scores[$userId] = $value === false || $value === null ? 0 : (int) $value;
        }

        return $this->scores[$userId];
    }

    /** Автор записи или комментария, которому принадлежит цель реакции. */
    private function authorIdFor(string $type, int $targetId): ?int
    {
        if ($type === 'entry') {
            $value = Db::run(
                "SELECT `author_id` FROM `entries` WHERE `id` = ? LIMIT 1",
                [$targetId]
            )->fetchColumn();
        } else {
            $value = Db::run(
                "SELECT `user_id` FROM `comments` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1",
                [$targetId]
            )->fetchColumn();
        }

        $authorId = $value === false || $value === null ? 0 : (int) $value;

        return $authorId > 0 ? $authorId : null;
    }
}
