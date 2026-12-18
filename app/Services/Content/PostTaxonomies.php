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
    /** @param list<string> $tags */
    public static function sync(int $postId, ?int $categoryId, array $tags): void
    {
        Taxonomy::detachAll($postId);

        $termIds = [];
        if ($categoryId !== null) {
            $termIds[$categoryId] = true;
        }

        foreach ($tags as $tagName) {
            $tag = Taxonomy::findBySlug(Taxonomy::TAG, Post::makeSlug($tagName));
            $tid = $tag !== null
                ? (int) $tag['id']
                : Taxonomy::createTaxonomy(Taxonomy::TAG, $tagName);

            if ($tid > 0) {
                $termIds[$tid] = true;
            }
        }

        Taxonomy::attach($postId, array_keys($termIds));
    }
}
