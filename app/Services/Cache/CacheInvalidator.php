<?php

declare(strict_types=1);

namespace App\Services\Cache;

use App\Models\Taxonomy;

/**
 * Какие теги страничного кэша устаревают после изменения данных.
 *
 * Отдельный класс без побочных эффектов: список тегов считается здесь,
 * удаление делает PageCache::forgetTags(). Правила проверяются тестами
 * без поднятия сервера.
 */
final class CacheInvalidator
{
    /**
     * Комментарий: страница поста, главная (свежие комментарии и счётчики),
     * архив и страницы категорий/тегов поста.
     *
     * @param array<int, array<string, mixed>> $terms термины поста (Taxonomy::forPostAllTypes)
     * @return array<int, string>
     */
    public static function forComment(?int $postId, array $terms = [], ?string $parentType = null): array
    {
        $tags = [CacheTags::HOME, CacheTags::ARCHIVE];

        if ($parentType === 'question') {
            $tags[] = CacheTags::QUESTIONS;
        }

        if ($postId !== null && $postId > 0) {
            $tags[] = CacheTags::post($postId);
        }

        if ($terms !== []) {
            $tags[] = CacheTags::CATEGORIES;
        }

        foreach ($terms as $term) {
            $termId = (int) ($term['id'] ?? 0);
            if ($termId > 0) {
                $tags[] = CacheTags::term($termId);
            }

            $taxonomy = (string) ($term['taxonomy'] ?? '');
            $slug = trim((string) ($term['slug'] ?? ''), '/');
            if ($slug !== '' && in_array($taxonomy, [Taxonomy::CATEGORY, Taxonomy::TAG], true)) {
                $tags[] = CacheTags::termSlug($taxonomy, $slug);
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * Реакция: счётчики видны на странице поста и в списках.
     *
     * @return array<int, string>
     */
    public static function forReaction(?int $postId): array
    {
        $tags = [CacheTags::HOME, CacheTags::ARCHIVE];

        if ($postId !== null && $postId > 0) {
            $tags[] = CacheTags::post($postId);
        }

        return $tags;
    }

    /**
     * Термин: главная, список раздела (категории или архив), страница термина
     * под старым и новым слагом.
     *
     * @return array<int, string>
     */
    public static function forTerm(string $type, ?int $id = null, ?string $oldSlug = null, ?string $newSlug = null): array
    {
        $tags = [
            CacheTags::HOME,
            $type === Taxonomy::TAG ? CacheTags::ARCHIVE : CacheTags::CATEGORIES,
        ];

        if ($id !== null && $id > 0) {
            $tags[] = CacheTags::term($id);
        }

        foreach ([$oldSlug, $newSlug] as $slug) {
            $slug = trim((string) $slug, '/');
            if ($slug !== '') {
                $tags[] = CacheTags::termSlug($type, $slug);
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * Все переводы термина: страницы каждого перевода и списки терминов.
     *
     * @param array<int, array<string, mixed>> $terms строки с id и slug
     * @return array<int, string>
     */
    public static function forTermGroup(string $type, array $terms, ?string $oldSlug = null, ?string $newSlug = null): array
    {
        $tags = [
            CacheTags::HOME,
            $type === Taxonomy::TAG ? CacheTags::ARCHIVE : CacheTags::CATEGORIES,
        ];

        foreach ($terms as $term) {
            $id = (int) ($term['id'] ?? 0);
            if ($id > 0) {
                $tags[] = CacheTags::term($id);
            }
            $slug = trim((string) ($term['slug'] ?? ''), '/');
            if ($slug !== '') {
                $tags[] = CacheTags::termSlug($type, $slug);
            }
        }

        foreach ([$oldSlug, $newSlug] as $slug) {
            $slug = trim((string) $slug, '/');
            if ($slug !== '') {
                $tags[] = CacheTags::termSlug($type, $slug);
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * Все версии записи из одной группы переводов: их страницы и общие списки.
     *
     * @param array<int, int> $postIds id записей группы
     * @return array<int, string>
     */
    public static function forPostGroup(array $postIds): array
    {
        $tags = [
            CacheTags::HOME,
            CacheTags::ARCHIVE,
            CacheTags::CATEGORIES,
            CacheTags::SEARCH,
        ];

        foreach ($postIds as $postId) {
            $postId = (int) $postId;
            if ($postId > 0) {
                $tags[] = CacheTags::post($postId);
            }
        }

        return array_values(array_unique($tags));
    }
}
