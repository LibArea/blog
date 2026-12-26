<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Назначения модераторов разделов (категорий).
 *
 * Таблица `section_moderators` хранит пары «пользователь ↔ категория».
 * Список читается один раз на запрос и кэшируется; изменения сбрасывают кэш.
 */
final class SectionModerator
{
    private const TABLE = 'section_moderators';

    /** @var array<int, list<int>>|null кэш на запрос: userId => list<categoryId> */
    private static ?array $byUser = null;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<int, list<int>> userId => list<categoryId> */
    public function all(): array
    {
        if (self::$byUser !== null) {
            return self::$byUser;
        }

        $rows = $this->db->run(
            "SELECT `user_id`, `category_id` FROM `" . self::TABLE . "`
             ORDER BY `user_id` ASC, `category_id` ASC"
        )->fetchAll();

        $map = [];
        foreach ((array) $rows as $row) {
            $userId = (int) ($row['user_id'] ?? 0);
            $categoryId = (int) ($row['category_id'] ?? 0);
            if ($userId > 0 && $categoryId > 0) {
                $map[$userId][] = $categoryId;
            }
        }

        foreach ($map as $userId => $categoryIds) {
            $map[$userId] = array_values(array_unique($categoryIds));
        }

        return self::$byUser = $map;
    }

    /** @return list<int> */
    public function categoriesForUser(int $userId): array
    {
        if ($userId < 1) {
            return [];
        }

        return $this->all()[$userId] ?? [];
    }

    /** @return list<int> */
    public function usersForCategory(int $categoryId): array
    {
        if ($categoryId < 1) {
            return [];
        }

        $users = [];
        foreach ($this->all() as $userId => $categoryIds) {
            if (in_array($categoryId, $categoryIds, true)) {
                $users[] = $userId;
            }
        }
        sort($users);

        return $users;
    }

    /** @param array<int, mixed> $categoryIds */
    public function replaceForUser(int $userId, array $categoryIds): void
    {
        if ($userId < 1) {
            return;
        }

        $ids = self::normalizeIds($categoryIds);
        $db = $this->db;

        $db->transaction(static function () use ($db, $userId, $ids): void {
            $db->run("DELETE FROM `" . self::TABLE . "` WHERE `user_id` = ?", [$userId]);
            foreach ($ids as $categoryId) {
                $db->run(
                    "INSERT IGNORE INTO `" . self::TABLE . "` (`user_id`, `category_id`) VALUES (?, ?)",
                    [$userId, $categoryId]
                );
            }
        });

        self::clearCache();
    }

    /** @param array<int, mixed> $userIds */
    public function replaceForCategory(int $categoryId, array $userIds): void
    {
        if ($categoryId < 1) {
            return;
        }

        $ids = self::normalizeIds($userIds);
        $db = $this->db;

        $db->transaction(static function () use ($db, $categoryId, $ids): void {
            $db->run("DELETE FROM `" . self::TABLE . "` WHERE `category_id` = ?", [$categoryId]);
            foreach ($ids as $userId) {
                $db->run(
                    "INSERT IGNORE INTO `" . self::TABLE . "` (`user_id`, `category_id`) VALUES (?, ?)",
                    [$userId, $categoryId]
                );
            }
        });

        self::clearCache();
    }

    public static function clearCache(): void
    {
        self::$byUser = null;
    }

    /**
     * @param array<int, mixed> $ids
     * @return list<int>
     */
    private static function normalizeIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0
        )));
    }
}
