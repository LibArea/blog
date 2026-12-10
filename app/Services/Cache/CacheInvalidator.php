<?php

declare(strict_types=1);

namespace App\Services\Cache;

use App\Models\Taxonomy;

/**
 * Какие страницы кэша устаревают после изменения данных.
 *
 * Отдельный класс без побочных эффектов: списки путей считаются здесь,
 * удаление делает PageCache::forget(). Так правила инвалидации можно
 * проверить тестами, не поднимая сервер.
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
    public static function forComment(string $slug, array $terms = []): array
    {
        $paths = ['/', '/archive'];

        $slug = trim($slug, '/');
        if ($slug !== '') {
            $paths[] = '/' . $slug;
        }

        if ($terms !== []) {
            $paths[] = '/categories';
        }

        foreach ($terms as $term) {
            $termSlug = (string) ($term['slug'] ?? '');
            if ($termSlug === '') {
                continue;
            }

            $paths[] = ((string) ($term['taxonomy'] ?? '') === Taxonomy::TAG ? '/tag/' : '/category/') . $termSlug;
        }

        return array_values(array_unique($paths));
    }

    /**
     * Реакция: счётчики видны на странице поста и в списках.
     *
     * @return array<int, string>
     */
    public static function forReaction(string $slug): array
    {
        $paths = ['/', '/archive'];

        $slug = trim($slug, '/');
        if ($slug !== '') {
            $paths[] = '/' . $slug;
        }

        return $paths;
    }
}
