<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Settings;
use App\Models\Taxonomy;
use App\Services\Http\Url;
use Hleb\Base\Controller;
use App\Models\PostQuery;
use App\Models\PostContent;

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

        $urls = [
            ['loc' => Url::absolute('/'), 'priority' => '1.0', 'changefreq' => 'daily'],
            ['loc' => Url::absolute('/archive'), 'priority' => '0.5', 'changefreq' => 'weekly'],
            ['loc' => Url::absolute('/categories'), 'priority' => '0.5', 'changefreq' => 'weekly'],
        ];

        foreach (PostQuery::sitemapEntries() as $row) {
            $urls[] = [
                'loc' => Url::absolute('/' . $row['slug']),
                'lastmod' => $row['updated_at'] ?? $row['published_at'] ?? null,
                'priority' => '0.8',
                'changefreq' => 'monthly',
            ];
        }

        foreach (Taxonomy::all(Taxonomy::CATEGORY) as $category) {
            $urls[] = [
                'loc' => Url::absolute('/category/' . $category['slug']),
                'priority' => '0.4',
                'changefreq' => 'weekly',
            ];
        }

        foreach (Taxonomy::all(Taxonomy::TAG) as $tag) {
            $urls[] = [
                'loc' => Url::absolute('/tag/' . $tag['slug']),
                'priority' => '0.3',
                'changefreq' => 'weekly',
            ];
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        foreach ($urls as $url) {
            $xml .= '  <url><loc>' . $this->e($url['loc']) . '</loc>';
            if (!empty($url['lastmod'])) {
                $xml .= '<lastmod>' . $this->e(date('c', strtotime((string) $url['lastmod']))) . '</lastmod>';
            }
            $xml .= '<changefreq>' . $url['changefreq'] . '</changefreq>'
                . '<priority>' . $url['priority'] . '</priority></url>' . "\n";
        }

        return $xml . '</urlset>';
    }

    public function feed(): string
    {
        $this->response()->setHeader('Content-Type', 'application/rss+xml; charset=utf-8');

        $site = (string) Settings::value('site.name');
        $description = (string) Settings::value('site.description');
        $posts = PostQuery::latestPublished(20);

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:media="http://search.yahoo.com/mrss/">'
            . '<channel>'
            . '<title>' . $this->e($site) . '</title>'
            . '<link>' . $this->e(Url::absolute('/')) . '</link>'
            . '<description>' . $this->e($description) . '</description>'
            . '<language>ru</language>'
            . '<lastBuildDate>' . date('c') . '</lastBuildDate>'
            . '<atom:link href="' . $this->e(Url::absolute('/feed')) . '" rel="self" type="application/rss+xml"/>';

        foreach ($posts as $post) {
            $link = Url::absolute('/' . $post['slug']);
            $teaser = (string) ($post['excerpt'] ?? '');
            $fullHtml = PostContent::contentHtml($post);
            $body = $fullHtml !== '' ? $fullHtml : ($teaser !== '' ? ('<p>' . $this->e($teaser) . '</p>') : '');

            $xml .= '<item>'
                . '<title>' . $this->e((string) $post['title']) . '</title>'
                . '<link>' . $this->e($link) . '</link>'
                . '<guid isPermaLink="true">' . $this->e($link) . '</guid>'
                . '<pubDate>' . date('c', strtotime((string) ($post['published_at'] ?? 'now'))) . '</pubDate>';

            if (!empty($post['cover_path'])) {
                $imageUrl = Url::absolute($post['cover_path']);
                $mime = $this->mimeFromPath((string) $post['cover_path']);
                $xml .= '<enclosure url="' . $this->e($imageUrl) . '" type="' . $mime . '"/>'
                    . '<media:content url="' . $this->e($imageUrl) . '" medium="image">'
                    . '<media:title>' . $this->e((string) $post['title']) . '</media:title>'
                    . '</media:content>';
            }

            $xml .= '<description>' . $this->cdata($body) . '</description>'
                . '</item>';
        }

        return $xml . '</channel></rss>';
    }

    public function robots(): string
    {
        $this->response()->setHeader('Content-Type', 'text/plain; charset=utf-8');

        if (Settings::flag('service.demo') || Settings::flag('service.maintenance')) {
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
            . 'Sitemap: ' . Url::absolute('/sitemap.xml') . "\n";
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
