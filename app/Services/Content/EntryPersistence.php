<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Contracts\Database;
use App\Models\Entry;
use App\Models\EntryAdminQuery;
use App\Models\EntryAuthor;
use App\Models\EntryRevision;
use App\Models\EntrySlug;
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
    public function __construct(
        private readonly Database $database,
        private readonly Entry $entry,
        private readonly EntryAdminQuery $entryAdminQuery,
        private readonly EntryAuthor $entryAuthor,
        private readonly EntryRevision $entryRevision,
        private readonly EntrySlug $entrySlug,
        private readonly EntryTaxonomies $taxonomies,
    ) {
    }

    /**
     * Создать запись и связанные данные в одной транзакции и сбросить кэш.
     *
     * @param array<string, mixed> $fields поля для Entry::createPost()
     * @param list<string> $tags
     * @param list<int> $coAuthorIds
     * @param \Closure(int): void|null $afterCreate дополнительные поля типа
     */
    public function create(
        array $fields,
        int $authorId,
        ?int $categoryId,
        array $tags,
        array $coAuthorIds,
        ?string $taxonomyLocale = null,
        ?\Closure $afterCreate = null
    ): int {
        $fields['author_id'] = $authorId;

        $id = (int) $this->database->transaction(function () use ($fields, $authorId, $categoryId, $tags, $coAuthorIds, $taxonomyLocale, $afterCreate): int {
            $id = $this->entry->createPost($fields);

            $this->taxonomies->sync($id, $categoryId, $tags, $taxonomyLocale);

            if ($afterCreate !== null) {
                $afterCreate($id);
            }

            $this->entryAuthor->sync($id, $coAuthorIds, $authorId);
            $this->snapshot($id, $authorId, 'create');

            return $id;
        });
        $this->invalidate($id);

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
    public function update(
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
        $updated = (bool) $this->database->transaction(function () use ($id, $fields, $expectedVersion, $oldSlug, $locale, $categoryId, $tags, $coAuthorIds, $ownerId, $userId, $taxonomyLocale, $beforeSnapshot): bool {
            if (!$this->entry->updatePost($id, $fields, $expectedVersion)) {
                return false;
            }

            $this->entrySlug->remember($id, $oldSlug, (string) ($fields['slug'] ?? ''), $locale);
            $this->taxonomies->sync($id, $categoryId, $tags, $taxonomyLocale);

            if ($beforeSnapshot !== null) {
                $beforeSnapshot($id);
            }

            if ($coAuthorIds !== null) {
                $this->entryAuthor->sync($id, $coAuthorIds, $ownerId);
            }

            $this->snapshot($id, $userId, 'save');

            return true;
        });
        if ($updated) {
            $this->invalidate($id);
        }

        return $updated;
    }

    /** Сбросить страничный кэш всех переводов этой записи. */
    private function invalidate(int $postId): void
    {
        $row = $this->entryAdminQuery->findForEdit($postId);
        if ($row === null) {
            return;
        }
        PageCache::forgetTags(CacheInvalidator::forPostGroup($this->entryAdminQuery->translationGroupIds($row)));
    }

    private function snapshot(int $postId, int $userId, string $reason): void
    {
        $row = $this->entryAdminQuery->findForEdit($postId);
        if ($row !== null) {
            $this->entryRevision->snapshot($postId, $row, $userId, $reason);
        }
    }
}
