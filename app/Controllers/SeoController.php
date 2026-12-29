<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Taxonomy;
use App\Services\Http\Url;
use App\Services\I18n\ContentLocale;
use Hleb\Base\Controller;
use App\Models\EntryContent;
use App\Services\Content\EntryAccess;

/**
 * Машинно-читаемые адреса: sitemap.xml, RSS и robots.txt.
 *
 * Генерируются приложением, а не статикой: адрес сайта и список записей
 * всегда актуальны.
 */
final class SeoController extends Controller
{
    public function sitemap(): string
    {
        $this->response()->setHeader('Content-Type', 'application/xml; charset=utf-8');

        $lastPostUpdate = $this->container->entryQuery()->lastPublishedUpdate();

        $urls = [];
        $locales = \App\Services\I18n\ContentI18n::enabled()
            ? \App\Services\I18n\ContentI18n::contentLocales()
            : [ContentLocale::current()];
        foreach ($locales as $locale) {
            $urls[] = ['loc' => Url::absolute(Url::content('/', $locale)), 'lastmod' => $lastPostUpdate, 'priority' => '1.0', 'changefreq' => 'daily'];
            $urls[] = ['loc' => Url::absolute(Url::content('/archive', $locale)), 'lastmod' => $lastPostUpdate, 'priority' => '0.5', 'changefreq' => 'weekly'];
            $urls[] = ['loc' => Url::absolute(Url::content('/categories', $locale)), 'priority' => '0.5', 'changefreq' => 'weekly'];
        }

        foreach ($this->container->entryQuery()->sitemapEntries() as $row) {
            $locale = (string) ($row['locale'] ?? $locales[0]);
            $urls[] = [
                'loc' => Url::absolute(\App\Services\Content\EntryTypes::url((string) ($row['type'] ?? 'post'), (string) $row['slug'], $locale)),
                'lastmod' => $row['updated_at'] ?? $row['published_at'] ?? null,
                'priority' => '0.8',
                'changefreq' => 'monthly',
            ];
        }

        $categoryUpdated = $this->container->taxonomy()->lastPostUpdateById(Taxonomy::CATEGORY);
        foreach ($locales as $locale) {
            foreach ($this->container->taxonomy()->allForAdmin(Taxonomy::CATEGORY, $locale) as $category) {
                // Пустые категории не индексируются — и в карту сайта не попадают.
                if ((int) ($category['cnt'] ?? 0) < 1) {
                    continue;
                }

                $slug = (string) $category['slug'];
                $urls[] = [
                    'loc' => Url::absolute(Url::term('category', $slug, $locale)),
                    'lastmod' => $categoryUpdated[(int) $category['id']] ?? null,
                    'priority' => '0.4',
                    'changefreq' => 'weekly',
                ];
            }
        }

        $minTagPosts = $this->container->typedSettings()->number('seo.tags_min_posts', 0, 50);
        $tagUpdated = $this->container->taxonomy()->lastPostUpdateById(Taxonomy::TAG);
        foreach ($locales as $locale) {
            foreach ($this->container->taxonomy()->allForAdmin(Taxonomy::TAG, $locale) as $tag) {
                // Тонкие теги отдаются с noindex — в карте сайта им места нет.
                if ($minTagPosts > 0 && (int) ($tag['cnt'] ?? 0) < $minTagPosts) {
                    continue;
                }

                $slug = (string) $tag['slug'];
                $urls[] = [
                    'loc' => Url::absolute(Url::term('tag', $slug, $locale)),
                    'lastmod' => $tagUpdated[(int) $tag['id']] ?? null,
                    'priority' => '0.3',
                    'changefreq' => 'weekly',
                ];
            }
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        foreach ($urls as $url) {
            $xml .= '  <url><loc>' . $this->e($url['loc']) . '</loc>';
            $lastmod = !empty($url['lastmod']) ? strtotime((string) $url['lastmod']) : false;
            if ($lastmod !== false) {
                $xml .= '<lastmod>' . $this->e(date('c', $lastmod)) . '</lastmod>';
            }
            $xml .= '<changefreq>' . $url['changefreq'] . '</changefreq>'
                . '<priority>' . $url['priority'] . '</priority></url>' . "\n";
        }

        return $xml . '</urlset>';
    }

    public function feed(): string
    {
        $this->response()->setHeader('Content-Type', 'application/rss+xml; charset=utf-8');

        return $this->rssChannel(
            $this->container->entryQuery()->latestPublished(20),
            [
                'title' => (string) $this->container->typedSettings()->value('site.name'),
                'link' => Url::absolute(Url::content('/')),
                'description' => (string) $this->container->typedSettings()->value('site.description'),
                'self' => Url::absolute(Url::content(route('feed'))),
            ]
        );
    }

    /**
     * RSS конкретной категории: /category/{slug}/feed.
     */
    public function categoryFeed(string $slug): string
    {
        $category = $this->container->taxonomy()->findBySlug(Taxonomy::CATEGORY, $slug);
        if ($category === null) {
            throw new \Hleb\Http404NotFoundException();
        }

        $this->response()->setHeader('Content-Type', 'application/rss+xml; charset=utf-8');

        $site = (string) $this->container->typedSettings()->value('site.name');
        $feedTitle = $site !== '' ? $site . ' — ' . (string) $category['name'] : (string) $category['name'];

        return $this->rssChannel(
            $this->container->taxonomy()->posts(Taxonomy::CATEGORY, $slug, 20, 0, (int) $category['id']),
            [
                'title' => $feedTitle,
                'link' => Url::absolute(Url::term('category', $slug)),
                'description' => (string) ($category['description'] ?: $this->container->typedSettings()->value('site.description')),
                'self' => Url::absolute(Url::content(route('category.feed', ['slug' => rawurlencode($slug)]))),
            ]
        );
    }

    /**
     * JSON Feed 1.1: /feed.json.
     *
     * @see https://www.jsonfeed.org/version/1.1/
     */
    public function feedJson(): string
    {
        $this->response()->setHeader('Content-Type', 'application/feed+json; charset=utf-8');

        $site = (string) $this->container->typedSettings()->value('site.name');
        $description = (string) $this->container->typedSettings()->value('site.description');
        $entries = $this->container->entryQuery()->latestPublished(20);

        $items = [];
        $ids = array_map(static fn (array $p): int => (int) ($p['id'] ?? 0), $entries);
        $tagsMap = $this->container->taxonomy()->tagsForPosts($ids);

        foreach ($entries as $entry) {
            $url = Url::absolute(\App\Services\Content\EntryTypes::url(
                (string) ($entry['type'] ?? 'post'),
                (string) $entry['slug'],
                isset($entry['locale']) && (string) $entry['locale'] !== '' ? (string) $entry['locale'] : null
            ));

            $item = [
                'id' => $url,
                'url' => $url,
                'title' => (string) $entry['title'],
                'content_html' => $this->contentHtmlOrTeaser($entry),
                'date_published' => $this->iso((string) ($entry['published_at'] ?? '')),
            ];

            $modified = (string) ($entry['updated_at'] ?? '');
            if ($modified !== '' && $modified !== (string) ($entry['published_at'] ?? '')) {
                $item['date_modified'] = $this->iso($modified);
            }

            $tags = $tagsMap[(int) ($entry['id'] ?? 0)] ?? [];
            if ($tags !== []) {
                $item['tags'] = array_column($tags, 'name');
            }

            if (!empty($entry['cover_path'])) {
                $imageUrl = Url::absolute((string) $entry['cover_path']);
                $item['image'] = $imageUrl;
                $item['attachments'][] = [
                    'url' => $imageUrl,
                    'mime_type' => $this->mimeFromPath((string) $entry['cover_path']),
                    'size_in_bytes' => null,
                    'title' => (string) $entry['title'],
                ];
            }

            $items[] = $item;
        }

        $feed = [
            'version' => 'https://jsonfeed.org/version/1.1',
            'title' => $site,
            'home_page_url' => Url::absolute(Url::content('/')),
            'feed_url' => Url::absolute(Url::content(route('feed.json'))),
            'language' => ContentLocale::current(),
            'description' => $description,
            'items' => $items,
        ];

        return (string) json_encode(
            $feed,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP
        );
    }

    /** Общая генерация RSS-канала.
     *
     * @param array<int, array<string, mixed>> $entries
     * @param array{title:string, link:string, description:string, self:string} $meta
     */
    private function rssChannel(array $entries, array $meta): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:media="http://search.yahoo.com/mrss/">'
            . '<channel>'
            . '<title>' . $this->e($meta['title']) . '</title>'
            . '<link>' . $this->e((string) $meta['link']) . '</link>'
            . '<description>' . $this->e($meta['description']) . '</description>'
            . '<language>' . $this->e(ContentLocale::current()) . '</language>'
            . '<lastBuildDate>' . date(DATE_RSS) . '</lastBuildDate>'
            . '<atom:link href="' . $this->e((string) $meta['self']) . '" rel="self" type="application/rss+xml"/>';

        foreach ($entries as $entry) {
            $xml .= $this->rssItem($entry);
        }

        return $xml . '</channel></rss>';
    }

    /** Один <item> RSS.
     *
     * @param array<string, mixed> $entry
     */
    private function rssItem(array $entry): string
    {
        $link = Url::absolute(\App\Services\Content\EntryTypes::url(
            (string) ($entry['type'] ?? 'post'),
            (string) $entry['slug'],
            isset($entry['locale']) && (string) $entry['locale'] !== '' ? (string) $entry['locale'] : null
        ));

        $published = strtotime((string) ($entry['published_at'] ?? 'now'));
        $pubDate = date(DATE_RSS, $published === false ? time() : $published);

        $item = '<item>'
            . '<title>' . $this->e((string) $entry['title']) . '</title>'
            . '<link>' . $this->e($link) . '</link>'
            . '<guid isPermaLink="true">' . $this->e($link) . '</guid>'
            . '<pubDate>' . $pubDate . '</pubDate>';

        if (!empty($entry['cover_path'])) {
            $imageUrl = Url::absolute((string) $entry['cover_path']);
            $mime = $this->mimeFromPath((string) $entry['cover_path']);
            $size = (int) ($entry['cover_bytes'] ?? 0);
            if ($size > 0) {
                $item .= '<enclosure url="' . $this->e($imageUrl) . '" type="' . $mime . '" length="' . $size . '"/>';
            }
            $item .= '<media:content url="' . $this->e($imageUrl) . '" medium="image">'
                . '<media:title>' . $this->e((string) $entry['title']) . '</media:title>'
                . '</media:content>';
        }

        return $item . '<description>' . $this->cdata($this->contentHtmlOrTeaser($entry)) . '</description></item>';
    }

    /** Полный HTML поста либо анонс, если контента нет.
     *
     * @param array<string, mixed> $entry
     */
    private function contentHtmlOrTeaser(array $entry): string
    {
        if (!EntryAccess::requiresPurchase($entry)) {
            $fullHtml = EntryContent::contentHtml($entry);
            if ($fullHtml !== '') {
                return $fullHtml;
            }
        }

        $teaser = (string) ($entry['excerpt'] ?? '');

        return $teaser !== '' ? ('<p>' . $this->e($teaser) . '</p>') : '';
    }

    /** Дата в атомарном формате; пустая строка для некорректного значения. */
    private function iso(string $value): string
    {
        $ts = strtotime($value);

        return $ts === false ? '' : date('c', $ts);
    }

    public function robots(): string
    {
        $this->response()->setHeader('Content-Type', 'text/plain; charset=utf-8');

        if ($this->container->typedSettings()->flag('service.demo') || $this->container->typedSettings()->flag('service.maintenance')) {
            return "User-agent: *\nDisallow: /\n";
        }

        return "User-agent: *\n"
            . "Disallow: /admin\n"
            . "Disallow: /cron/\n"
            . "Disallow: /install.php\n"
            . "Disallow: /login\n"
            . "Disallow: /register\n"
            . "Disallow: /search\n"
            . "Allow: /\n"
            . "\n"
            . 'Sitemap: ' . Url::absolute(Url::content(route('sitemap'))) . "\n";
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** CDATA-обёртка для HTML-контента: экранирует только возможный конец секции. */
    private function cdata(string $value): string
    {
        $value = str_replace(']]>', ']]]]><![CDATA[>', $value);

        return '<![CDATA[' . $value . ']]>';
    }

    /** MIME-тип изображения по расширению пути. */
    private function mimeFromPath(string $path): string
    {
        return match (strtolower((string) pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            default => 'image/jpeg',
        };
    }
}
