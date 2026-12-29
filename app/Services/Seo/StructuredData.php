<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Services\Images\ImageProcessor;
use App\Services\I18n\ContentLocale;
use App\Services\I18n\TranslatorService;
use App\Services\Http\Url;

/**
 * JSON-LD разметка schema.org: Organization, WebSite, BlogPosting, CollectionPage,
 * ItemList и BreadcrumbList.
 */
final class StructuredData
{
    /**
     * @param array<string, mixed>|null $post подготовленная запись (EntryContent::decorate)
     * @param array<string, mixed>|null $listing описание страницы-списка (ListingSchema)
     */
    public static function json(?array $post = null, ?array $listing = null): string
    {
        $base = Url::base();
        $siteName = trim(\App\Repositories\SettingsLocator::get()->value('site.name')) ?: 'Блог';
        $orgId = $base . '/#organization';
        $websiteId = $base . '/#website';

        $organization = [
            '@type' => 'Organization',
            '@id' => $orgId,
            'name' => $siteName,
            'url' => $base,
        ];
        $logo = trim(\App\Repositories\SettingsLocator::get()->value('seo.og_image'));
        if ($logo !== '') {
            $organization['logo'] = Url::absolute($logo);
        }

        $website = [
            '@type' => 'WebSite',
            '@id' => $websiteId,
            'url' => $base,
            'name' => $siteName,
            'inLanguage' => ContentLocale::current(),
            'publisher' => ['@id' => $orgId],
            'potentialAction' => [
                '@type' => 'SearchAction',
                'target' => [
                    '@type' => 'EntryPoint',
                    'urlTemplate' => Url::absolute(Url::content(route('search'))) . '?q={search_term_string}',
                ],
                'query-input' => 'required name=search_term_string',
            ],
        ];

        $graph = [$organization, $website];

        if ($post !== null && trim((string) ($post['title'] ?? '')) !== '') {
            $postType = (string) ($post['type'] ?? 'post');
            $url = Url::absolute(\App\Services\Content\EntryTypes::url($postType, (string) ($post['slug'] ?? '')));
            $description = trim((string) ($post['seo_description'] ?? ''));
            if ($description === '') {
                $description = trim((string) ($post['excerpt'] ?? ''));
            }
            if ($description === '') {
                $description = trim((string) ($post['card_excerpt'] ?? ''));
            }

            $article = [
                '@type' => 'BlogPosting',
                '@id' => $url . '#article',
                'mainEntityOfPage' => ['@id' => $url],
                'headline' => mb_substr((string) $post['title'], 0, 110),
                'datePublished' => self::iso((string) ($post['published_at'] ?? '')),
                'dateModified' => self::iso((string) ($post['updated_at'] ?? ($post['published_at'] ?? ''))),
                'author' => [
                    '@type' => 'Person',
                    'name' => (string) ($post['author_name'] ?? $siteName),
                ],
                'publisher' => ['@id' => $orgId],
                'inLanguage' => ContentLocale::current(),
            ];

            if ($description !== '') {
                $article['description'] = mb_substr($description, 0, 300);
            }

            $image = trim((string) ($post['cover_image'] ?? $post['cover_path'] ?? ''));
            if ($image !== '') {
                $article['image'] = Url::absolute(ImageProcessor::variantPath($image, 1024));
            }

            $graph[] = $article;

            $crumbs = [[
                '@type' => 'ListItem',
                'position' => 1,
                'name' => TranslatorService::instance()->t('crumbs.home'),
                'item' => Url::absolute(Url::content('/')),
            ]];
            if (!empty($post['category_name'])) {
                $crumbs[] = [
                    '@type' => 'ListItem',
                    'position' => 2,
                    'name' => (string) $post['category_name'],
                    'item' => Url::absolute(Url::term('category', (string) ($post['category_slug'] ?? ''))),
                ];
            }
            $crumbs[] = [
                '@type' => 'ListItem',
                'position' => count($crumbs) + 1,
                'name' => (string) $post['title'],
                'item' => $url,
            ];

            $graph[] = [
                '@type' => 'BreadcrumbList',
                '@id' => $url . '#breadcrumbs',
                'itemListElement' => $crumbs,
            ];
        }

        if ($listing !== null) {
            $pageUrl = (string) ($listing['url'] ?? $base);

            if (($listing['type'] ?? 'CollectionPage') === 'ProfilePage') {
                $graph[] = self::profile($listing, $websiteId);
            } else {
                $graph[] = self::collection($listing, $websiteId);
            }

            if (($listing['items'] ?? []) !== []) {
                $graph[] = self::itemList((array) $listing['items'], $pageUrl . '#items');
            }

            if (($listing['crumbs'] ?? []) !== []) {
                $graph[] = self::breadcrumbs((array) $listing['crumbs'], $pageUrl . '#breadcrumbs');
            }
        }

        $json = json_encode(
            ['@context' => 'https://schema.org', '@graph' => $graph],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        return is_string($json) ? $json : '{}';
    }

    /**
     * Страница-список: CollectionPage.
     *
     * @param array<string, mixed> $listing
     * @return array<string, mixed>
     */
    private static function collection(array $listing, string $websiteId): array
    {
        $url = (string) ($listing['url'] ?? '');
        $title = trim((string) ($listing['title'] ?? ''));
        $description = trim((string) ($listing['description'] ?? ''));
        $items = (array) ($listing['items'] ?? []);

        $page = [
            '@type' => 'CollectionPage',
            '@id' => $url . '#collection',
            'url' => $url,
            'isPartOf' => ['@id' => $websiteId],
            'inLanguage' => ContentLocale::current(),
        ];

        if ($title !== '') {
            $page['name'] = $title;
        }
        if ($description !== '') {
            $page['description'] = mb_substr($description, 0, 300);
        }
        if ($items !== []) {
            $page['mainEntity'] = ['@id' => $url . '#items'];
        }

        return $page;
    }

    /**
     * Страница автора: ProfilePage с Person в mainEntity.
     *
     * @param array<string, mixed> $listing
     * @return array<string, mixed>
     */
    private static function profile(array $listing, string $websiteId): array
    {
        $url = (string) ($listing['url'] ?? '');
        $title = trim((string) ($listing['title'] ?? ''));
        $description = trim((string) ($listing['description'] ?? ''));
        $person = (array) ($listing['person'] ?? []);

        $page = [
            '@type' => 'ProfilePage',
            '@id' => $url . '#profile',
            'url' => $url,
            'isPartOf' => ['@id' => $websiteId],
            'inLanguage' => ContentLocale::current(),
        ];

        $name = trim((string) ($person['name'] ?? ''));
        if ($name !== '') {
            $page['mainEntity'] = [
                '@type' => 'Person',
                'name' => $name,
                'url' => $url,
            ];

            $image = trim((string) ($person['image'] ?? ''));
            if ($image !== '') {
                $page['mainEntity']['image'] = $image;
            }
        }

        if ($title !== '') {
            $page['name'] = $title;
        }
        if ($description !== '') {
            $page['description'] = mb_substr($description, 0, 300);
        }

        return $page;
    }

    /**
     * Список записей страницы-списка.
     *
     * @param array<int, mixed> $items
     * @return array<string, mixed>
     */
    private static function itemList(array $items, string $id): array
    {
        $elements = [];
        foreach (array_values($items) as $index => $item) {
            $element = [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'url' => (string) ($item['url'] ?? ''),
            ];

            $name = trim((string) ($item['name'] ?? ''));
            if ($name !== '') {
                $element['name'] = $name;
            }

            $elements[] = $element;
        }

        return [
            '@type' => 'ItemList',
            '@id' => $id,
            'numberOfItems' => count($elements),
            'itemListElement' => $elements,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $crumbs
     * @return array<string, mixed>
     */
    private static function breadcrumbs(array $crumbs, string $id): array
    {
        $elements = [];
        foreach (array_values($crumbs) as $index => $crumb) {
            $elements[] = [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => (string) ($crumb['name'] ?? ''),
                'item' => (string) ($crumb['url'] ?? ''),
            ];
        }

        return [
            '@type' => 'BreadcrumbList',
            '@id' => $id,
            'itemListElement' => $elements,
        ];
    }

    private static function iso(string $value): string
    {
        $ts = strtotime($value);

        return $ts === false ? '' : date('c', $ts);
    }
}
