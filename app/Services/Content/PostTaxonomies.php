<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Models\Post;
use App\Models\Taxonomy;

/**
 * Сохранение рубрики и тегов записи в term_relationships.
 */
final class PostTaxonomies
{
    /**
     * @param list<string> $tags
     * @param string|null $locale язык тегов; null — текущий язык с fallback
     *                            (как у Taxonomy::findBySlug()), иначе точная локаль
     */
    public static function sync(int $postId, ?int $categoryId, array $tags, ?string $locale = null): void
    {
        Taxonomy::detachAll($postId);

        $termIds = [];
        if ($categoryId !== null) {
            $termIds[$categoryId] = true;
        }

        // Существующие теги ищем одной выборкой; создаём только недостающие.
        $pending = [];
        foreach ($tags as $tagName) {
            if (trim($tagName) === '') {
                continue;
            }
            $slug = Post::makeSlug($tagName);
            if (!isset($pending[$slug])) {
                $pending[$slug] = $tagName;
            }
        }

        $targetLocale = null;
        if ($locale !== null) {
            $targetLocale = \App\Services\I18n\Locales::canonical($locale)
                ?? \App\Services\I18n\ContentI18n::defaultLocale();
            $existing = $pending === []
                ? []
                : Taxonomy::findBySlugsExact(Taxonomy::TAG, array_keys($pending), $targetLocale);
        } else {
            $existing = $pending === []
                ? []
                : Taxonomy::findBySlugs(Taxonomy::TAG, array_keys($pending));
        }

        foreach ($pending as $slug => $tagName) {
            $tag = $existing[$slug] ?? null;
            $tid = $tag !== null
                ? (int) $tag['id']
                : ($targetLocale !== null
                    ? Taxonomy::createTaxonomy(Taxonomy::TAG, $tagName, $slug, null, null, null, null, $targetLocale)
                    : Taxonomy::createTaxonomy(Taxonomy::TAG, $tagName, $slug));

            if ($tid > 0) {
                $termIds[$tid] = true;
            }
        }

        Taxonomy::attach($postId, array_keys($termIds));
    }
}
