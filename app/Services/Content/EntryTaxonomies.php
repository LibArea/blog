<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Models\Entry;

/**
 * Сохранение рубрики и тегов записи в term_relationships.
 */
final class EntryTaxonomies
{
    /**
     * @param list<string> $tags
     * @param string|null $locale язык тегов; null — текущий язык с fallback
     *                            (как у \App\Bootstrap\BaseContainer::instance()->taxonomy()->findBySlug()), иначе точная локаль
     */
    public static function sync(int $postId, ?int $categoryId, array $tags, ?string $locale = null): void
    {
        \App\Bootstrap\BaseContainer::instance()->taxonomy()->detachAll($postId);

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
                : \App\Bootstrap\BaseContainer::instance()->taxonomy()->findBySlugsExact(\App\Models\Taxonomy::TAG, array_keys($pending), $targetLocale);
        } else {
            $existing = $pending === []
                ? []
                : \App\Bootstrap\BaseContainer::instance()->taxonomy()->findBySlugs(\App\Models\Taxonomy::TAG, array_keys($pending));
        }

        foreach ($pending as $slug => $tagName) {
            $tag = $existing[$slug] ?? null;
            $tid = $tag !== null
                ? (int) $tag['id']
                : ($targetLocale !== null
                    ? \App\Bootstrap\BaseContainer::instance()->taxonomy()->createTaxonomy(\App\Models\Taxonomy::TAG, $tagName, $slug, null, null, null, null, $targetLocale)
                    : \App\Bootstrap\BaseContainer::instance()->taxonomy()->createTaxonomy(\App\Models\Taxonomy::TAG, $tagName, $slug));

            if ($tid > 0) {
                $termIds[$tid] = true;
            }
        }

        \App\Bootstrap\BaseContainer::instance()->taxonomy()->attach($postId, array_keys($termIds));
    }
}
