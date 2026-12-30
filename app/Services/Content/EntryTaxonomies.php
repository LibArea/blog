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
     *                            (как у \App\Bootstrap\BaseContainer::instance()->taxonomy()->findBySlug()), иначе точная локаль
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
            if (trim($tagName) === '') {
                continue;
            }
            $slug = Entry::makeSlug($tagName);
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
                : $this->taxonomy->findBySlugsExact(Taxonomy::TAG, array_keys($pending), $targetLocale);
        } else {
            $existing = $pending === []
                ? []
                : $this->taxonomy->findBySlugs(Taxonomy::TAG, array_keys($pending));
        }

        foreach ($pending as $slug => $tagName) {
            $tag = $existing[$slug] ?? null;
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
