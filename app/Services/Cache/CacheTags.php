<?php

declare(strict_types=1);

namespace App\Services\Cache;

/**
 * Имена тегов страничного кэша.
 *
 * Страницы помечаются сущностями и контекстами, а инвалидация удаляет всё,
 * что помечено затронутым тегом. Формат стабилен и не зависит от URL.
 */
final class CacheTags
{
    public const HOME = 'listing:home';

    public const ARCHIVE = 'listing:archive';

    public const CATEGORIES = 'listing:categories';

    public const SEARCH = 'listing:search';

    public const QUESTIONS = 'listing:questions';

    public static function post(int $id): string
    {
        return 'post:' . $id;
    }

    public static function term(int $id): string
    {
        return 'term:' . $id;
    }

    public static function termSlug(string $taxonomy, string $slug): string
    {
        return 'term:' . trim($taxonomy, '/') . ':' . ltrim($slug, '/');
    }

    public static function listingType(string $type): string
    {
        return 'listing:type:' . $type;
    }

    public static function author(string|int $idOrUsername): string
    {
        return 'author:' . $idOrUsername;
    }

    public static function locale(string $locale): string
    {
        return 'locale:' . $locale;
    }

    public static function contentLocale(string $locale): string
    {
        return 'content_locale:' . $locale;
    }

    public static function theme(string $theme): string
    {
        return 'theme:' . $theme;
    }
}
