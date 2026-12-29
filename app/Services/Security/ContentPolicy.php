<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Services\Content\ContentAccess;
use App\Services\Content\EntryTypes;

/**
 * Единая политика доступа к контенту.
 *
 * Сводит вместе глобальные права роли, права типа записи, право content.create
 * и назначение модератором раздела. Контроллеры, middleware и плагины должны
 * спрашивать доступ здесь, а не собирать проверку из Gate/EntryTypes вручную.
 */
final class ContentPolicy
{
    /**
     * Может ли пользователь управлять всеми записями типа (глобальное право).
     *
     * @param array<string, mixed>|null $user
     */
    public static function canManageType(string $type, int $userId, ?array $user = null): bool
    {
        return Gate::allows($userId, EntryTypes::capability($type), $user);
    }

    /**
     * Может ли пользователь создавать записи типа: право типа или content.create
     * для типов, где авторам разрешено вести свои записи (author_create).
     *
     * @param array<string, mixed>|null $user
     */
    public static function canCreateType(string $type, int $userId, ?array $user = null): bool
    {
        return self::canManageType($type, $userId, $user)
            || (EntryTypes::allowsAuthorCreate($type) && Gate::allows($userId, 'content.create', $user));
    }

    /**
     * Доступ к разделу админки типа: право типа, content.create или назначение
     * модератором раздела (конкретные записи всё равно проверяет canManagePost).
     *
     * @param array<string, mixed>|null $user
     */
    public static function canAccessTypeSection(string $type, int $userId, ?array $user = null): bool
    {
        return self::canCreateType($type, $userId, $user)
            || (EntryTypes::capability($type) === 'content.edit' && self::moderatedCategoryIds($userId) !== []);
    }

    /**
     * Может ли пользователь управлять всеми записями типа в разделе: глобальное
     * право типа или назначение модератором этого раздела.
     *
     * @param array<string, mixed>|null $user
     */
    public static function canManageTypeInCategory(string $type, ?int $categoryId, int $userId, ?array $user = null): bool
    {
        if (self::canManageType($type, $userId, $user)) {
            return true;
        }

        return $categoryId !== null
            && $categoryId > 0
            && Gate::allows($userId, EntryTypes::capability($type), $user, ['type' => $type, 'category' => $categoryId]);
    }

    /**
     * Может ли пользователь публиковать запись типа сразу (без очереди модерации).
     *
     * @param array<string, mixed>|null $user
     */
    public static function canPublishType(string $type, ?int $categoryId, int $userId, ?array $user = null): bool
    {
        return self::canManageTypeInCategory($type, $categoryId, $userId, $user);
    }

    /**
     * Может ли пользователь модерировать запись: право её типа глобально или
     * назначение модератором раздела, в котором состоит запись. Право
     * content.create на свою запись модерации не даёт.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed>|null $user
     */
    public static function canModeratePost(array $post, int $userId, ?array $user = null): bool
    {
        $type = (string) ($post['type'] ?? '');
        if (self::canManageType($type, $userId, $user)) {
            return true;
        }

        $postId = (int) ($post['id'] ?? 0);
        if ($postId < 1) {
            return false;
        }

        foreach (\App\Bootstrap\BaseContainer::instance()->taxonomy()->categoryIdsForPost($postId) as $categoryId) {
            if (Gate::allows($userId, EntryTypes::capability($type), $user, ['type' => $type, 'category' => $categoryId])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Может ли пользователь управлять записью по праву её типа или общему
     * content.edit (без учёта раздела): используется для видимости приватных
     * и защищённых паролем записей.
     *
     * @param array<string, mixed>|null $user
     */
    public static function canManageTypeOrEditContent(string $type, int $userId, ?array $user = null): bool
    {
        if (EntryTypes::exists($type)) {
            if (self::canManageType($type, $userId, $user)) {
                return true;
            }
            if (!EntryTypes::allowsAuthorCreate($type)) {
                return false;
            }
        }

        return Gate::allows($userId, 'content.edit', $user);
    }

    /**
     * Может ли пользователь управлять конкретной записью: право типа (включая
     * модератора её раздела) или content.create для своей/соавторской записи.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed>|null $user
     */
    public static function canManagePost(array $post, int $userId, ?array $user = null): bool
    {
        $type = (string) ($post['type'] ?? '');
        $managesAll = self::canModeratePost($post, $userId, $user);
        $canCreate = EntryTypes::allowsAuthorCreate($type) && Gate::allows($userId, 'content.create', $user);
        $isCoAuthor = $canCreate
            && !$managesAll
            && (int) ($post['author_id'] ?? 0) !== $userId
            && \App\Bootstrap\BaseContainer::instance()->entryAuthor()->isCoAuthor((int) ($post['id'] ?? 0), $userId);

        return ContentAccess::canManage($post, $userId, $managesAll, $canCreate, $isCoAuthor);
    }

    /** @return list<int> разделы, где пользователь — модератор */
    public static function moderatedCategoryIds(int $userId): array
    {
        return SectionModerators::categoriesOf($userId);
    }
}
