<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Models\Db;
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
        Db::run('DELETE FROM `term_relationships` WHERE `post_id` = ?', [$postId]);

        if ($categoryId !== null) {
            Db::run(
                'INSERT INTO `term_relationships` (`post_id`, `taxonomy_id`) VALUES (?, ?)',
                [$postId, $categoryId]
            );
        }

        foreach ($tags as $tagName) {
            $tag = Taxonomy::findBySlug(Taxonomy::TAG, Post::makeSlug($tagName));
            $tid = $tag !== null
                ? (int) $tag['id']
                : Taxonomy::createTaxonomy(Taxonomy::TAG, $tagName);

            Db::run(
                'INSERT INTO `term_relationships` (`post_id`, `taxonomy_id`) VALUES (?, ?)',
                [$postId, $tid]
            );
        }
    }
}
