<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Bootstrap\BaseContainer;
use App\Services\Content\EntryTypes;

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
        return BaseContainer::instance()->sectionModerator()->all();
    }

    /** @return list<int> */
    public static function categoriesOf(int $userId): array
    {
        return BaseContainer::instance()->sectionModerator()->categoriesForUser($userId);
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
        BaseContainer::instance()->sectionModerator()->replaceForUser($userId, $categoryIds);
    }

    /** @return list<int> id пользователей-модераторов раздела */
    public static function usersForCategory(int $categoryId): array
    {
        return BaseContainer::instance()->sectionModerator()->usersForCategory($categoryId);
    }

    /**
     * Заменить список модераторов раздела (пустой список снимает всех).
     *
     * @param array<int, mixed> $userIds
     */
    public static function setUsersForCategory(int $categoryId, array $userIds): void
    {
        BaseContainer::instance()->sectionModerator()->replaceForCategory($categoryId, $userIds);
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
            return $targetCapability === EntryTypes::capability($type);
        }

        return in_array($targetCapability, self::CONTENT_CAPABILITIES, true);
    }
}
