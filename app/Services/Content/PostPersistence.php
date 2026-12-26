<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Bootstrap\BaseContainer;
use App\Models\Db;
use App\Models\Post;
use App\Services\Cache\CacheInvalidator;
use App\Services\Cache\PageCache;

/**
 * Общий конвейер сохранения записи: транзакция, таксономии, соавторы,
 * снимок ревизии и сброс страничного кэша.
 *
 * Его используют все пути сохранения — PostCreator и PostUpdater (фронт,
 * плагины, API) и PostAdminService (админка постов и универсальная админка
 * типов), чтобы порядок шагов и побочных эффектов не расходился.
 */
final class PostPersistence
{
    /**
     * Создать запись и связанные данные в одной транзакции и сбросить кэш.
     *
     * @param array<string, mixed> $fields поля для Post::createPost()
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

        $id = (int) Db::transaction(function () use ($fields, $authorId, $categoryId, $tags, $coAuthorIds, $taxonomyLocale, $afterCreate): int {
            $id = BaseContainer::instance()->post()->createPost($fields);

            PostTaxonomies::sync($id, $categoryId, $tags, $taxonomyLocale);

            if ($afterCreate !== null) {
                $afterCreate($id);
            }

            BaseContainer::instance()->postAuthor()->sync($id, $coAuthorIds, $authorId);
            self::snapshot($id, $authorId, 'create');

            return $id;
        });
        self::invalidate($id);

        return $id;
    }

    /**
     * Обновить запись с проверкой оптимистичной версии и сбросить кэш.
     *
     * @param array<string, mixed> $fields поля для Post::updatePost()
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
        $updated = (bool) Db::transaction(function () use ($id, $fields, $expectedVersion, $oldSlug, $locale, $categoryId, $tags, $coAuthorIds, $ownerId, $userId, $taxonomyLocale, $beforeSnapshot): bool {
            if (!BaseContainer::instance()->post()->updatePost($id, $fields, $expectedVersion)) {
                return false;
            }

            BaseContainer::instance()->postSlug()->remember($id, $oldSlug, (string) ($fields['slug'] ?? ''), $locale);
            PostTaxonomies::sync($id, $categoryId, $tags, $taxonomyLocale);

            if ($beforeSnapshot !== null) {
                $beforeSnapshot($id);
            }

            if ($coAuthorIds !== null) {
                BaseContainer::instance()->postAuthor()->sync($id, $coAuthorIds, $ownerId);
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
        $row = BaseContainer::instance()->postAdminQuery()->findForEdit($postId);
        if ($row === null) {
            return;
        }
        PageCache::forgetTags(CacheInvalidator::forPostGroup(BaseContainer::instance()->postAdminQuery()->translationGroupIds($row)));
    }

    private static function snapshot(int $postId, int $userId, string $reason): void
    {
        $row = BaseContainer::instance()->postAdminQuery()->findForEdit($postId);
        if ($row !== null) {
            BaseContainer::instance()->postRevision()->snapshot($postId, $row, $userId, $reason);
        }
    }
}
