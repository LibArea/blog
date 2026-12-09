<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Models\Settings;
use App\Services\Images\ImageProcessor;
use App\Services\I18n\TranslatorService;
use App\Services\Http\Url;

/**
 * JSON-LD разметка schema.org: Organization, WebSite, BlogPosting, BreadcrumbList.
 */
final class StructuredData
{
    /**
     * @param array<string, mixed>|null $post подготовленная запись (PostContent::decorate)
     */
    public static function json(?array $post = null): string
    {
        $base = Url::base();
        $siteName = trim(Settings::value('site.name')) ?: 'Блог';
        $orgId = $base . '/#organization';
        $websiteId = $base . '/#website';

        $organization = [
            '@type' => 'Organization',
            '@id' => $orgId,
            'name' => $siteName,
            'url' => $base,
        ];
        $logo = trim(Settings::value('seo.og_image'));
        if ($logo !== '') {
            $organization['logo'] = Url::absolute($logo);
        }

        $website = [
            '@type' => 'WebSite',
            '@id' => $websiteId,
            'url' => $base,
            'name' => $siteName,
            'publisher' => ['@id' => $orgId],
            'potentialAction' => [
                '@type' => 'SearchAction',
                'target' => [
                    '@type' => 'EntryPoint',
                    'urlTemplate' => $base . '/search?q={search_term_string}',
                ],
                'query-input' => 'required name=search_term_string',
            ],
        ];

        $graph = [$organization, $website];

        if ($post !== null && trim((string) ($post['title'] ?? '')) !== '') {
            $url = Url::absolute('/' . ltrim((string) ($post['slug'] ?? ''), '/'));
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
                'inLanguage' => TranslatorService::instance()->locale(),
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
                'name' => 'Главная',
                'item' => $base . '/',
            ]];
            if (!empty($post['category_name'])) {
                $crumbs[] = [
                    '@type' => 'ListItem',
                    'position' => 2,
                    'name' => (string) $post['category_name'],
                    'item' => $base . '/category/' . rawurlencode((string) ($post['category_slug'] ?? '')),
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

        $json = json_encode(
            ['@context' => 'https://schema.org', '@graph' => $graph],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        return is_string($json) ? $json : '{}';
    }

    private static function iso(string $value): string
    {
        $ts = strtotime($value);

        return $ts === false ? '' : date('c', $ts);
    }
}
