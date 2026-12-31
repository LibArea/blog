<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Models\Entry;
use App\Models\Taxonomy;

/**
 * Сохранение рубрики и тегов записи в term_relationships.
 */
final class EntryTaxonomies
{
    public function __construct(private readonly Taxonomy $taxonomy)
    {
    }

    /**
     * @param list<string> $tags
     * @param string|null $locale язык тегов; null — текущий язык с fallback
     *                            (как у \App\Models\Taxonomy::findBySlug()), иначе точная локаль
     */
    public function sync(int $postId, ?int $categoryId, array $tags, ?string $locale = null): void
    {
        $this->taxonomy->detachAll($postId);

        $termIds = [];
        if ($categoryId !== null) {
            $termIds[$categoryId] = true;
        }

        // Существующие теги ищем одной выборкой; создаём только недостающие.
        $pending = [];
        foreach ($tags as $tagName) {
            $tagName = trim((string) $tagName);
            if ($tagName === '') {
                continue;
            }
            $slug = (string) Entry::makeSlug($tagName);
            if ($slug !== '' && !isset($pending[$slug])) {
                $pending[$slug] = $tagName;
            }
        }

        // PHP превращает строковый ключ «2026» в int; для SQL-выборки
        // и createTaxonomy() тип должен остаться строковым.
        $slugs = array_map('strval', array_keys($pending));
        $targetLocale = null;
        if ($locale !== null) {
            $targetLocale = \App\Services\I18n\Locales::canonical($locale)
                ?? \App\Services\I18n\ContentI18n::defaultLocale();
            $existing = $pending === []
                ? []
                : $this->taxonomy->findBySlugsExact(Taxonomy::TAG, $slugs, $targetLocale);
        } else {
            $existing = $pending === []
                ? []
                : $this->taxonomy->findBySlugs(Taxonomy::TAG, $slugs);
        }

        foreach (array_keys($pending) as $slugKey) {
            $slug = (string) $slugKey;
            $tagName = (string) $pending[$slugKey];
            $tag = $existing[$slugKey] ?? null;
            $tid = $tag !== null
                ? (int) $tag['id']
                : ($targetLocale !== null
                    ? $this->taxonomy->createTaxonomy(Taxonomy::TAG, $tagName, $slug, null, null, null, null, $targetLocale)
                    : $this->taxonomy->createTaxonomy(Taxonomy::TAG, $tagName, $slug));

            if ($tid > 0) {
                $termIds[$tid] = true;
            }
        }

        $this->taxonomy->attach($postId, array_keys($termIds));
    }
}
