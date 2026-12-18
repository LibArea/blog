<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\Settings;
use App\Services\Content\PostTypes;

/**
 * Модераторы разделов (категорий).
 *
 * Назначения хранятся в настройке `moderation.section_moderators` как JSON
 * вида { "<userId>": [categoryId, ...] }. Модератор раздела получает права на
 * управление контентом и очередью модерации только в своих категориях — через
 * Gate::allows($userId, $cap, null, ['type' => ..., 'category' => $categoryId]).
 *
 * Глобальные права роли при этом сохраняются: администратор и роли с общим
 * правом типа видят все разделы, как раньше.
 */
final class SectionModerators
{
    public const KEY = 'moderation.section_moderators';

    /** Права, которые модератор раздела получает в пределах своего раздела без контекста типа. */
    public const CONTENT_CAPABILITIES = ['content.edit', 'comment.moderate'];

    /** @return array<int, list<int>> userId => list<categoryId> */
    public static function all(): array
    {
        try {
            $raw = Settings::get(self::KEY, '');
        } catch (\Throwable) {
            return [];
        }

        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            return [];
        }

        $map = [];
        foreach ($data as $userId => $categoryIds) {
            $userId = (int) $userId;
            if ($userId < 1 || !is_array($categoryIds)) {
                continue;
            }

            $ids = array_values(array_unique(array_filter(
                array_map('intval', $categoryIds),
                static fn (int $id): bool => $id > 0
            )));
            if ($ids !== []) {
                $map[$userId] = $ids;
            }
        }

        return $map;
    }

    /** @return list<int> */
    public static function categoriesOf(int $userId): array
    {
        if ($userId < 1) {
            return [];
        }

        return self::all()[$userId] ?? [];
    }

    public static function isModerator(int $userId, int $categoryId): bool
    {
        return $userId > 0
            && $categoryId > 0
            && in_array($categoryId, self::categoriesOf($userId), true);
    }

    /**
     * Записать пользователю его разделы (пустой список снимает назначение).
     *
     * @param array<int, mixed> $categoryIds
     */
    public static function setForUser(int $userId, array $categoryIds): void
    {
        if ($userId < 1) {
            return;
        }

        $map = self::all();
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $categoryIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($ids === []) {
            unset($map[$userId]);
        } else {
            $map[$userId] = $ids;
        }

        self::save($map);
    }

    /** @return list<int> id пользователей-модераторов раздела */
    public static function usersForCategory(int $categoryId): array
    {
        if ($categoryId < 1) {
            return [];
        }

        $users = [];
        foreach (self::all() as $userId => $categoryIds) {
            if (in_array($categoryId, $categoryIds, true)) {
                $users[] = $userId;
            }
        }
        sort($users);

        return $users;
    }

    /**
     * Заменить список модераторов раздела (пустой список снимает всех).
     *
     * @param array<int, mixed> $userIds
     */
    public static function setUsersForCategory(int $categoryId, array $userIds): void
    {
        if ($categoryId < 1) {
            return;
        }

        $selected = array_values(array_unique(array_filter(
            array_map('intval', $userIds),
            static fn (int $id): bool => $id > 0
        )));

        $next = [];
        foreach (self::all() as $userId => $categoryIds) {
            $without = array_values(array_filter(
                $categoryIds,
                static fn (int $id): bool => $id !== $categoryId
            ));
            if ($without !== []) {
                $next[$userId] = $without;
            }
        }

        foreach ($selected as $userId) {
            $list = $next[$userId] ?? [];
            $list[] = $categoryId;
            $list = array_values(array_unique($list));
            sort($list);
            $next[$userId] = $list;
        }

        self::save($next);
    }

    /** @param array<int, list<int>> $map */
    private static function save(array $map): void
    {
        $serialized = [];
        foreach ($map as $id => $list) {
            $serialized[(string) $id] = array_values($list);
        }

        Settings::set(self::KEY, json_encode((object) $serialized, JSON_UNESCAPED_UNICODE) ?: '{}');
    }

    /**
     * Покрывает ли назначение модератора раздела запрошенное право.
     *
     * В контексте типа модератор раздела управляет контентом этого типа;
     * без типа — только общими правами на контент и модерацию комментариев.
     */
    public static function covers(string $targetCapability, ?string $type): bool
    {
        if ($type !== null) {
            return $targetCapability === PostTypes::capability($type);
        }

        return in_array($targetCapability, self::CONTENT_CAPABILITIES, true);
    }
}
