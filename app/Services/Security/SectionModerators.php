<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\SectionModerator;
use App\Services\Content\PostTypes;

/**
 * Модераторы разделов (категорий).
 *
 * Назначения хранятся в таблице `section_moderators` (модель SectionModerator).
 * Модератор раздела получает права на управление контентом и очередью
 * модерации только в своих категориях — через Gate::allows($userId, $cap, null,
 * ['type' => ..., 'category' => $categoryId]) и ContentPolicy.
 *
 * Глобальные права роли при этом сохраняются: администратор и роли с общим
 * правом типа видят все разделы, как раньше.
 */
final class SectionModerators
{
    /** Права, которые модератор раздела получает в пределах своего раздела без контекста типа. */
    public const CONTENT_CAPABILITIES = ['content.edit', 'comment.moderate'];

    /** @return array<int, list<int>> userId => list<categoryId> */
    public static function all(): array
    {
        return SectionModerator::all();
    }

    /** @return list<int> */
    public static function categoriesOf(int $userId): array
    {
        return SectionModerator::categoriesForUser($userId);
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
        SectionModerator::replaceForUser($userId, $categoryIds);
    }

    /** @return list<int> id пользователей-модераторов раздела */
    public static function usersForCategory(int $categoryId): array
    {
        return SectionModerator::usersForCategory($categoryId);
    }

    /**
     * Заменить список модераторов раздела (пустой список снимает всех).
     *
     * @param array<int, mixed> $userIds
     */
    public static function setUsersForCategory(int $categoryId, array $userIds): void
    {
        SectionModerator::replaceForCategory($categoryId, $userIds);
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
