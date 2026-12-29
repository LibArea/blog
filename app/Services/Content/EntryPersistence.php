<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Bootstrap\BaseContainer;
use App\Models\Entry;
use App\Services\Cache\CacheInvalidator;
use App\Services\Cache\PageCache;

/**
 * Общий конвейер сохранения записи: транзакция, таксономии, соавторы,
 * снимок ревизии и сброс страничного кэша.
 *
 * Его используют все пути сохранения — EntryCreator и EntryUpdater (фронт,
 * плагины, API) и EntryAdminService (админка постов и универсальная админка
 * типов), чтобы порядок шагов и побочных эффектов не расходился.
 */
final class EntryPersistence
{
    /**
     * Создать запись и связанные данные в одной транзакции и сбросить кэш.
     *
     * @param array<string, mixed> $fields поля для Entry::createPost()
     * @param list<string> $tags
     * @param list<int> $coAuthorIds
     * @param \Closure(int): void|null $afterCreate дополнительные поля типа
     */
    public static function create(
        array $fields,
        int $authorId,
        ?int $categoryId,
        array $tags,
        array $coAuthorIds,
        ?string $taxonomyLocale = null,
        ?\Closure $afterCreate = null
    ): int {
        $fields['author_id'] = $authorId;

        $id = (int) BaseContainer::instance()->database()->transaction(function () use ($fields, $authorId, $categoryId, $tags, $coAuthorIds, $taxonomyLocale, $afterCreate): int {
            $id = BaseContainer::instance()->entry()->createPost($fields);

            EntryTaxonomies::sync($id, $categoryId, $tags, $taxonomyLocale);

            if ($afterCreate !== null) {
                $afterCreate($id);
            }

            BaseContainer::instance()->entryAuthor()->sync($id, $coAuthorIds, $authorId);
            self::snapshot($id, $authorId, 'create');

            return $id;
        });
        self::invalidate($id);

        return $id;
    }

    /**
     * Обновить запись с проверкой оптимистичной версии и сбросить кэш.
     *
     * @param array<string, mixed> $fields поля для Entry::updatePost()
     * @param list<string> $tags
     * @param list<int>|null $coAuthorIds null — не менять соавторов
     * @param \Closure(int): void|null $beforeSnapshot дополнительные поля типа
     * @return bool false при конфликте версий
     */
    public static function update(
        int $id,
        array $fields,
        ?int $expectedVersion,
        string $oldSlug,
        string $locale,
        ?int $categoryId,
        array $tags,
        ?array $coAuthorIds,
        int $ownerId,
        int $userId,
        ?string $taxonomyLocale = null,
        ?\Closure $beforeSnapshot = null
    ): bool {
        $updated = (bool) BaseContainer::instance()->database()->transaction(function () use ($id, $fields, $expectedVersion, $oldSlug, $locale, $categoryId, $tags, $coAuthorIds, $ownerId, $userId, $taxonomyLocale, $beforeSnapshot): bool {
            if (!BaseContainer::instance()->entry()->updatePost($id, $fields, $expectedVersion)) {
                return false;
            }

            BaseContainer::instance()->entrySlug()->remember($id, $oldSlug, (string) ($fields['slug'] ?? ''), $locale);
            EntryTaxonomies::sync($id, $categoryId, $tags, $taxonomyLocale);

            if ($beforeSnapshot !== null) {
                $beforeSnapshot($id);
            }

            if ($coAuthorIds !== null) {
                BaseContainer::instance()->entryAuthor()->sync($id, $coAuthorIds, $ownerId);
            }

            self::snapshot($id, $userId, 'save');

            return true;
        });
        if ($updated) {
            self::invalidate($id);
        }

        return $updated;
    }

    /** Сбросить страничный кэш всех переводов этой записи. */
    private static function invalidate(int $postId): void
    {
        $row = BaseContainer::instance()->entryAdminQuery()->findForEdit($postId);
        if ($row === null) {
            return;
        }
        PageCache::forgetTags(CacheInvalidator::forPostGroup(BaseContainer::instance()->entryAdminQuery()->translationGroupIds($row)));
    }

    private static function snapshot(int $postId, int $userId, string $reason): void
    {
        $row = BaseContainer::instance()->entryAdminQuery()->findForEdit($postId);
        if ($row !== null) {
            BaseContainer::instance()->entryRevision()->snapshot($postId, $row, $userId, $reason);
        }
    }
}
