<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\Db;
use App\Models\Post;
use App\Models\PostAdminQuery;
use App\Models\PostAuthor;
use App\Models\PostAutosave;
use App\Models\PostRevision;
use App\Models\PostSlug;
use App\Models\Taxonomy;
use App\Services\Cache\CacheInvalidator;
use App\Services\Cache\PageCache;
use App\Services\I18n\ContentI18n;
use App\Services\I18n\Locales;

/**
 * Общие сценарии сохранения записей в админке: создание, обновление с
 * проверкой версии, соавторы, таксономии, снимок ревизии и автосохранение
 * при конфликте версий. Используется PostController и TypeRecordsController.
 */
final class PostAdminService
{
    public function __construct(private readonly PostFormService $forms)
    {
    }

    /**
     * Создать запись и связанные данные в одной транзакции.
     *
     * @param array<string, mixed> $data
     * @param \Closure(int): void|null $afterCreate дополнительные поля типа
     */
    public function create(array $data, int $userId, ?\Closure $afterCreate = null): int
    {
        $id = (int) Db::transaction(function () use ($data, $userId, $afterCreate): int {
            $id = Post::createPost($data + ['author_id' => $userId]);
            $this->forms->syncTaxonomies(
                $id,
                $this->categoryId($data),
                $this->tags($data),
                (string) ($data['locale'] ?? '')
            );

            if ($afterCreate !== null) {
                $afterCreate($id);
            }

            PostAuthor::sync($id, $this->forms->coAuthorIds(), $userId);
            $this->snapshot($id, $userId, 'create');

            return $id;
        });
        $this->invalidatePostGroup($id);

        return $id;
    }

    /**
     * Обновить запись с проверкой оптимистичной версии.
     *
     * @param array<string, mixed> $post текущая строка записи
     * @param array<string, mixed> $data новые данные
     * @param \Closure(int): void|null $beforeSnapshot дополнительные поля типа
     */
    public function update(
        int $id,
        array $post,
        array $data,
        ?int $expectedVersion,
        int $userId,
        ?\Closure $beforeSnapshot = null
    ): bool {
        $updated = (bool) Db::transaction(function () use ($id, $post, $data, $expectedVersion, $userId, $beforeSnapshot): bool {
            if (!Post::updatePost($id, $data, $expectedVersion)) {
                return false;
            }

            PostSlug::remember(
                $id,
                (string) ($post['slug'] ?? ''),
                (string) ($data['slug'] ?? ''),
                (string) ($data['locale'] ?? $post['locale'] ?? '')
            );
            $this->forms->syncTaxonomies(
                $id,
                $this->categoryId($data),
                $this->tags($data),
                (string) ($data['locale'] ?? $post['locale'] ?? '')
            );

            if ($beforeSnapshot !== null) {
                $beforeSnapshot($id);
            }

            PostAuthor::sync($id, $this->forms->coAuthorIds(), (int) ($post['author_id'] ?? 0));
            $this->snapshot($id, $userId, 'save');

            return true;
        });
        if ($updated) {
            $this->invalidatePostGroup($id);
        }

        return $updated;
    }

    /**
     * Создать черновик перевода записи на указанный язык.
     *
     * Если перевод этой группы и языка уже есть, новый не создаётся:
     * возвращается найденный id с created=false.
     *
     * @return array{id:int, created:bool}
     */
    public function createTranslation(int $sourceId, string $locale, int $userId): array
    {
        $canonical = Locales::canonical($locale);
        if ($canonical === null || !in_array($canonical, ContentI18n::contentLocales(), true)) {
            throw new \InvalidArgumentException('unsupported_locale');
        }

        $result = (array) Db::transaction(function () use ($sourceId, $canonical, $userId): array {
            $source = PostAdminQuery::findForEdit($sourceId);
            if ($source === null) {
                return ['id' => 0, 'created' => false];
            }

            $group = Post::ensureTranslationGroup($sourceId);
            $type = (string) $source['type'];
            $existing = PostAdminQuery::translationInGroup($group, $type, $canonical);
            if ($existing !== null) {
                return ['id' => (int) $existing['id'], 'created' => false];
            }

            $sourceSlug = (string) $source['slug'];
            $slug = Post::uniqueSlug(
                $sourceSlug !== '' ? $sourceSlug : (string) $source['title'],
                null,
                $canonical
            );

            $id = Post::createPost([
                'type' => $type,
                'locale' => $canonical,
                'translation_group' => $group,
                'status' => 'draft',
                'visibility' => (string) ($source['visibility'] ?? 'public'),
                'password_hash' => $source['password_hash'] ?? null,
                'price' => (int) ($source['price'] ?? 0),
                'currency' => (string) ($source['currency'] ?? 'RUB'),
                'title' => (string) ($source['title'] ?? ''),
                'slug' => $slug,
                'excerpt' => $source['excerpt'] ?? null,
                'content_json' => $source['content_json'] ?? null,
                'cover_id' => $source['cover_id'] ?? null,
                'author_id' => $userId,
                'seo_title' => $source['seo_title'] ?? null,
                'seo_description' => $source['seo_description'] ?? null,
                'in_sitemap' => (int) ($source['in_sitemap'] ?? 1),
                'is_pinned' => 0,
                'comments_closed' => (int) ($source['comments_closed'] ?? 0),
                'published_at' => null,
            ]);

            $this->syncTranslatedTaxonomies($id, Taxonomy::forPostAllTypes($sourceId), $canonical);

            $coAuthorIds = array_map(static fn (array $row): int => (int) $row['id'], PostAuthor::forPost($sourceId));
            PostAuthor::sync($id, $coAuthorIds, $userId);
            $this->snapshot($id, $userId, 'create');

            return ['id' => $id, 'created' => true];
        });
        if (!empty($result['created']) && $result['id'] > 0) {
            $this->invalidatePostGroup($result['id']);
        }

        return $result;
    }

    /**
     * Привязать к переводу записи переводы её категорий и тегов.
     *
     * @param array<int, array<string, mixed>> $terms термины исходной записи
     */
    public function syncTranslatedTaxonomies(int $postId, array $terms, string $locale): void
    {
        $ids = [];
        foreach ($terms as $term) {
            $mapped = $this->translateTerm($term, $locale);
            if ($mapped > 0) {
                $ids[$mapped] = true;
            }
        }

        Taxonomy::detachAll($postId);
        Taxonomy::attach($postId, array_keys($ids));
    }

    /**
     * Найти или создать перевод термина в целевой локали.
     *
     * @param array<string, mixed> $term
     */
    private function translateTerm(array $term, string $locale): int
    {
        $termId = (int) ($term['id'] ?? 0);
        $taxonomy = (string) ($term['taxonomy'] ?? '');
        if ($termId < 1 || $taxonomy === '') {
            return 0;
        }

        $group = trim((string) ($term['translation_group'] ?? ''));
        if ($group === '') {
            $group = Taxonomy::ensureTranslationGroup($termId);
        }

        $existing = Taxonomy::translationInGroup($group, $taxonomy, $locale);
        if ($existing !== null) {
            return (int) $existing['id'];
        }

        return Taxonomy::createTaxonomy(
            $taxonomy,
            (string) ($term['name'] ?? ''),
            (string) ($term['slug'] ?? ''),
            $term['description'] ?? null,
            $term['seo_title'] ?? null,
            $term['seo_description'] ?? null,
            $term['color'] ?? null,
            $locale,
            $group
        );
    }

    /** Сбросить страничный кэш всех переводов этой записи. */
    private function invalidatePostGroup(int $postId): void
    {
        $row = PostAdminQuery::findForEdit($postId);
        if ($row === null) {
            return;
        }
        PageCache::forgetTags(CacheInvalidator::forPostGroup(PostAdminQuery::translationGroupIds($row)));
    }

    /**
     * Сохранить присланный вариант при конфликте версий в автосохранение.
     *
     * @param array<string, mixed> $data
     */
    public function saveConflictAutosave(int $postId, array $data, int $userId): void
    {
        $content = $data['content_json'] ?? null;
        if (!is_string($content) || $content === '') {
            return;
        }

        PostAutosave::save($postId, [
            'title' => (string) ($data['title'] ?? ''),
            'excerpt' => isset($data['excerpt']) && is_string($data['excerpt']) ? $data['excerpt'] : null,
            'content_json' => $content,
        ], $userId);
    }

    /** @param array<string, mixed> $data */
    private function categoryId(array $data): ?int
    {
        return isset($data['category_id']) && is_int($data['category_id']) ? $data['category_id'] : null;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function tags(array $data): array
    {
        $tags = $data['tags'] ?? [];
        if (!is_array($tags)) {
            return [];
        }

        return array_values(array_map('strval', $tags));
    }

    private function snapshot(int $postId, int $userId, string $reason): void
    {
        $row = PostAdminQuery::findForEdit($postId);
        if ($row !== null) {
            PostRevision::snapshot($postId, $row, $userId, $reason);
        }
    }
}
