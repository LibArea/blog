<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\EntryAuthor;
use App\Models\Taxonomy;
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
    public function __construct(
        private readonly Gate $gate,
        private readonly Taxonomy $taxonomy,
        private readonly EntryAuthor $entryAuthor,
        private readonly SectionModerators $sectionModerators,
    ) {
    }

    /**
     * Может ли пользователь управлять всеми записями типа (глобальное право).
     *
     * @param array<string, mixed>|null $user
     */
    public function canManageType(string $type, int $userId, ?array $user = null): bool
    {
        return $this->gate->allows($userId, EntryTypes::capability($type), $user);
    }

    /**
     * Может ли пользователь создавать записи типа: право типа или content.create
     * для типов, где авторам разрешено вести свои записи (author_create).
     *
     * @param array<string, mixed>|null $user
     */
    public function canCreateType(string $type, int $userId, ?array $user = null): bool
    {
        return $this->canManageType($type, $userId, $user)
            || (EntryTypes::allowsAuthorCreate($type) && $this->gate->allows($userId, 'content.create', $user));
    }

    /**
     * Доступ к разделу админки типа: право типа, content.create или назначение
     * модератором раздела (конкретные записи всё равно проверяет canManagePost).
     *
     * @param array<string, mixed>|null $user
     */
    public function canAccessTypeSection(string $type, int $userId, ?array $user = null): bool
    {
        return $this->canCreateType($type, $userId, $user)
            || (EntryTypes::capability($type) === 'content.edit' && $this->moderatedCategoryIds($userId) !== []);
    }

    /**
     * Может ли пользователь управлять всеми записями типа в разделе: глобальное
     * право типа или назначение модератором этого раздела.
     *
     * @param array<string, mixed>|null $user
     */
    public function canManageTypeInCategory(string $type, ?int $categoryId, int $userId, ?array $user = null): bool
    {
        if ($this->canManageType($type, $userId, $user)) {
            return true;
        }

        return $categoryId !== null
            && $categoryId > 0
            && $this->gate->allows($userId, EntryTypes::capability($type), $user, ['type' => $type, 'category' => $categoryId]);
    }

    /**
     * Может ли пользователь публиковать запись типа сразу (без очереди модерации).
     *
     * @param array<string, mixed>|null $user
     */
    public function canPublishType(string $type, ?int $categoryId, int $userId, ?array $user = null): bool
    {
        return $this->canManageTypeInCategory($type, $categoryId, $userId, $user);
    }

    /**
     * Может ли пользователь модерировать запись: право её типа глобально или
     * назначение модератором раздела, в котором состоит запись. Право
     * content.create на свою запись модерации не даёт.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed>|null $user
     */
    public function canModeratePost(array $post, int $userId, ?array $user = null): bool
    {
        $type = (string) ($post['type'] ?? '');
        if ($this->canManageType($type, $userId, $user)) {
            return true;
        }

        $postId = (int) ($post['id'] ?? 0);
        if ($postId < 1) {
            return false;
        }

        foreach ($this->taxonomy->categoryIdsForPost($postId) as $categoryId) {
            if ($this->gate->allows($userId, EntryTypes::capability($type), $user, ['type' => $type, 'category' => $categoryId])) {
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
    public function canManageTypeOrEditContent(string $type, int $userId, ?array $user = null): bool
    {
        if (EntryTypes::exists($type)) {
            if ($this->canManageType($type, $userId, $user)) {
                return true;
            }
            if (!EntryTypes::allowsAuthorCreate($type)) {
                return false;
            }
        }

        return $this->gate->allows($userId, 'content.edit', $user);
    }

    /**
     * Может ли пользователь управлять конкретной записью: право типа (включая
     * модератора её раздела) или content.create для своей/соавторской записи.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed>|null $user
     */
    public function canManagePost(array $post, int $userId, ?array $user = null): bool
    {
        $type = (string) ($post['type'] ?? '');
        $managesAll = $this->canModeratePost($post, $userId, $user);
        $canCreate = EntryTypes::allowsAuthorCreate($type) && $this->gate->allows($userId, 'content.create', $user);
        $isCoAuthor = $canCreate
            && !$managesAll
            && (int) ($post['author_id'] ?? 0) !== $userId
            && $this->entryAuthor->isCoAuthor((int) ($post['id'] ?? 0), $userId);

        return ContentAccess::canManage($post, $userId, $managesAll, $canCreate, $isCoAuthor);
    }

    /** @return list<int> разделы, где пользователь — модератор */
    public function moderatedCategoryIds(int $userId): array
    {
        return $this->sectionModerators->categoriesOf($userId);
    }
}
