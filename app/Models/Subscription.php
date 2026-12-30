<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Полиморфные подписки: ветки комментариев, авторы, категории и теги.
 *
 * Цель хранится парой target_type + target_id. Связь с целью полиморфная,
 * поэтому внешнего ключа на target_id нет: целостность обеспечивает код
 * (и каскадное удаление пользователя через user_id).
 */
final class Subscription
{
    private const TABLE = 'subscriptions';

    /** Ветка комментариев: target_id — корневой комментарий. */
    public const COMMENT_THREAD = 'comment_thread';

    /** Автор записей: target_id — пользователь. */
    public const AUTHOR = 'author';

    /** Категория: target_id — taxonomy. */
    public const CATEGORY = 'category';

    /** Тег: target_id — taxonomy. */
    public const TAG = 'tag';

    public const TARGET_TYPES = [
        self::COMMENT_THREAD,
        self::AUTHOR,
        self::CATEGORY,
        self::TAG,
    ];

    public function __construct(private readonly Database $db)
    {
    }

    public static function isValidType(string $type): bool
    {
        return in_array($type, self::TARGET_TYPES, true);
    }

    /** Переключить подписку пользователя на цель; вернуть новое состояние. */
    public function toggle(int $userId, string $targetType, int $targetId): bool
    {
        if ($userId < 1 || $targetId < 1 || !self::isValidType($targetType)) {
            return false;
        }

        if ($this->isSubscribed($userId, $targetType, $targetId)) {
            $this->unsubscribe($userId, $targetType, $targetId);

            return false;
        }

        $this->subscribe($userId, $targetType, $targetId);

        return true;
    }

    /** Подписан ли пользователь на цель. */
    public function isSubscribed(int $userId, string $targetType, int $targetId): bool
    {
        if ($userId < 1 || $targetId < 1 || !self::isValidType($targetType)) {
            return false;
        }

        $row = $this->db->run(
            "SELECT `id` FROM `" . self::TABLE . "`
             WHERE `user_id` = ? AND `target_type` = ? AND `target_id` = ? LIMIT 1",
            [$userId, $targetType, $targetId]
        )->fetch();

        return is_array($row) && $row !== [];
    }

    /** Подписать пользователя на цель; повторная подписка ничего не меняет. */
    public function subscribe(int $userId, string $targetType, int $targetId): bool
    {
        if ($userId < 1 || $targetId < 1 || !self::isValidType($targetType)) {
            return false;
        }

        $this->db->run(
            "INSERT IGNORE INTO `" . self::TABLE . "` (`user_id`, `target_type`, `target_id`, `created_at`)
             VALUES (?, ?, ?, NOW())",
            [$userId, $targetType, $targetId]
        );

        return true;
    }

    /** Отписать пользователя от цели; отсутствие подписки не ошибка. */
    public function unsubscribe(int $userId, string $targetType, int $targetId): bool
    {
        if ($userId < 1 || $targetId < 1 || !self::isValidType($targetType)) {
            return false;
        }

        $this->db->run(
            "DELETE FROM `" . self::TABLE . "`
             WHERE `user_id` = ? AND `target_type` = ? AND `target_id` = ?",
            [$userId, $targetType, $targetId]
        );

        return true;
    }

    /**
     * Какие из целей этого типа уже отслеживает пользователь.
     *
     * @param array<int, int> $targetIds
     * @return array<int, true> id цели => true
     */
    public function subscribedTargets(int $userId, string $targetType, array $targetIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $targetIds))));
        if ($userId < 1 || !self::isValidType($targetType) || $ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->run(
            "SELECT `target_id` FROM `" . self::TABLE . "`
             WHERE `user_id` = ? AND `target_type` = ? AND `target_id` IN ($placeholders)",
            array_merge([$userId, $targetType], $ids)
        )->fetchAll();

        $out = [];
        foreach ((array) $rows as $row) {
            $out[(int) $row['target_id']] = true;
        }

        return $out;
    }

    /**
     * Пользователи, подписанные на цель.
     *
     * @return list<int>
     */
    public function subscriberIds(string $targetType, int $targetId): array
    {
        if ($targetId < 1 || !self::isValidType($targetType)) {
            return [];
        }

        $rows = $this->db->run(
            "SELECT `user_id` FROM `" . self::TABLE . "`
             WHERE `target_type` = ? AND `target_id` = ?",
            [$targetType, $targetId]
        )->fetchAll();

        return array_values(array_unique(array_map(
            static fn (array $row): int => (int) $row['user_id'],
            (array) $rows
        )));
    }
}
