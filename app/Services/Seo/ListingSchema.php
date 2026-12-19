<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Services\I18n\TranslatorService;
use App\Services\Http\Url;

/**
 * Данные для JSON-LD страниц-списков: CollectionPage + ItemList + BreadcrumbList.
 *
 * Заголовок и описание приходят из ListingSeo, чтобы разметка и meta-теги
 * не расходились. Ссылки — абсолютные, как требует schema.org.
 */
final class ListingSchema
{
    /**
     * Страница категории.
     *
     * @param array<string, mixed> $term
     * @param array{title: string, description: string} $seo
     * @param array<int, array<string, mixed>> $posts
     * @return array<string, mixed>
     */
    public static function category(array $term, array $seo, array $posts, int $page = 1): array
    {
        $slug = (string) ($term['slug'] ?? '');
        $termPath = '/category/' . rawurlencode($slug);
        $path = Url::content($termPath);

        return self::build($seo, $path, self::postItems($posts), [
            self::crumb(self::t('crumbs.home'), Url::content('/')),
            self::crumb(self::t('categories.title'), Url::content(route('categories'))),
            self::crumb((string) ($term['name'] ?? ''), $path),
        ], $page);
    }

    /**
     * Страница тега.
     *
     * @param array<string, mixed> $term
     * @param array{title: string, description: string} $seo
     * @param array<int, array<string, mixed>> $posts
     * @return array<string, mixed>
     */
    public static function tag(array $term, array $seo, array $posts, int $page = 1): array
    {
        $slug = (string) ($term['slug'] ?? '');
        $path = Url::content(route('tag.show', ['slug' => rawurlencode($slug)]));

        return self::build($seo, $path, self::postItems($posts), [
            self::crumb(self::t('crumbs.home'), Url::content('/')),
            self::crumb((string) ($term['name'] ?? ''), $path),
        ], $page);
    }

    /**
     * Архив за конкретный месяц.
     *
     * @param array{title: string, description: string} $seo
     * @param array<int, array<string, mixed>> $posts
     * @return array<string, mixed>
     */
    public static function archiveMonth(array $seo, array $posts, int $year, int $month): array
    {
        $label = str_pad((string) $month, 2, '0', STR_PAD_LEFT) . '.' . $year;
        $path = Url::content(route('archive.show', ['year' => $year, 'month' => $month]));

        return self::build($seo, $path, self::postItems($posts), [
            self::crumb(self::t('crumbs.home'), Url::content('/')),
            self::crumb(self::t('archive.title'), Url::content(route('archive'))),
            self::crumb($label, $path),
        ]);
    }

    /**
     * Общий архив (список месяцев).
     *
     * @param array{title: string, description: string} $seo
     * @return array<string, mixed>
     */
    public static function archive(array $seo): array
    {
        return self::build($seo, Url::content(route('archive')), [], [
            self::crumb(self::t('crumbs.home'), Url::content('/')),
            self::crumb(self::t('archive.title'), Url::content(route('archive'))),
        ]);
    }

    /**
     * Список всех категорий.
     *
     * @param array{title: string, description: string} $seo
     * @param array<int, array<string, mixed>> $terms
     * @return array<string, mixed>
     */
    public static function categories(array $seo, array $terms): array
    {
        $items = [];
        foreach ($terms as $term) {
            $slug = (string) ($term['slug'] ?? '');
            if ($slug === '') {
                continue;
            }

            $items[] = [
                'name' => (string) ($term['name'] ?? ''),
                'url' => Url::absolute(Url::content(route('category.show', ['slug' => rawurlencode($slug)]))),
            ];
        }

        return self::build($seo, Url::content(route('categories')), $items, [
            self::crumb(self::t('crumbs.home'), Url::content('/')),
            self::crumb(self::t('categories.title'), Url::content(route('categories'))),
        ]);
    }

    /**
     * Страница автора: ProfilePage с Person и списком его записей.
     *
     * @param array{title: string, description: string} $seo
     * @param array<int, array<string, mixed>> $posts
     * @param array<string, mixed> $author
     * @return array<string, mixed>
     */
    public static function author(array $seo, array $posts, array $author, int $page = 1, ?string $avatarPath = null): array
    {
        $username = (string) ($author['username'] ?? '');
        $id = (int) ($author['id'] ?? 0);
        $path = $id > 0 ? Url::author($id) : Url::author($username);

        $listing = self::build($seo, $path, self::postItems($posts), [
            self::crumb(self::t('crumbs.home'), Url::content('/')),
            self::crumb($username, $path),
        ], $page);

        $listing['type'] = 'ProfilePage';
        $listing['person'] = ['name' => $username];
        if ($avatarPath !== null && $avatarPath !== '') {
            $listing['person']['image'] = Url::absolute($avatarPath);
        }

        return $listing;
    }

    /**
     * @param array{title: string, description: string} $seo
     * @param array<int, array{name: string, url: string}> $items
     * @param array<int, array{name: string, url: string}> $crumbs
     * @return array<string, mixed>
     */
    private static function build(array $seo, string $path, array $items, array $crumbs, int $page = 1): array
    {
        $url = Url::absolute($path);
        if ($page > 1) {
            $url .= (str_contains($url, '?') ? '&' : '?') . 'page=' . $page;
        }

        return [
            'title' => $seo['title'],
            'description' => $seo['description'],
            'url' => $url,
            'items' => $items,
            'crumbs' => $crumbs,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $posts
     * @return array<int, array{name: string, url: string}>
     */
    private static function postItems(array $posts): array
    {
        $items = [];
        foreach ($posts as $post) {
            $slug = trim((string) ($post['slug'] ?? ''));
            if ($slug === '') {
                continue;
            }

            $items[] = [
                'name' => (string) ($post['title'] ?? ''),
                'url' => Url::absolute(Url::post($slug)),
            ];
        }

        return $items;
    }

    /** @return array{name: string, url: string} */
    private static function crumb(string $name, string $path): array
    {
        return ['name' => $name, 'url' => Url::absolute(Url::content($path))];
    }

    private static function t(string $key): string
    {
        return TranslatorService::instance()->t($key);
    }
}
