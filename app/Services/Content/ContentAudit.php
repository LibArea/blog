<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Models\Db;
use App\Models\Taxonomy;
use App\Models\PostContent;

/**
 * Отчёт по качеству контента: чего не хватает записям и куда ведут
 * битые внутренние ссылки.
 *
 * Только чтение: ничего не исправляет, чтобы не портить авторский текст.
 */
final class ContentAudit
{
    /** Служебные адреса, которые существуют всегда. */
    private const STATIC_PATHS = [
        '', '/', '/archive', '/search', '/categories', '/feed', '/sitemap.xml', '/robots.txt',
    ];

    /**
     * @return array{
     *     total:int,
     *     without_cover:array<int,array{id:int,title:string,slug:string}>,
     *     without_excerpt:array<int,array{id:int,title:string,slug:string}>,
     *     without_category:array<int,array{id:int,title:string,slug:string}>,
     *     images_without_alt:array<int,array{id:int,title:string,slug:string,count:int}>,
     *     broken:array<int,array{id:int,title:string,slug:string,url:string,reason:string}>,
     *     external:int
     * }
     */
    public function report(): array
    {
        $rows = Db::run(
            "SELECT p.`id`, p.`title`, p.`slug`, p.`excerpt`, p.`cover_id`, p.`content_json`
             FROM `posts` p
             WHERE p.`type` = 'post' AND p.`status` = 'published'
               AND p.`deleted_at` IS NULL
             ORDER BY p.`id` DESC"
        )->fetchAll();

        $rows = (array) $rows;
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);

        $categories = [];
        if ($ids !== []) {
            $categories = Taxonomy::categoryForPosts($ids);
        }

        $slugs = [];
        foreach (Db::run(
            "SELECT `slug` FROM `posts` WHERE `type` = 'post' AND `status` = 'published'
               AND `deleted_at` IS NULL"
        )->fetchAll() as $row) {
            $slugs[(string) $row['slug']] = true;
        }

        $report = [
            'total' => count($rows),
            'without_cover' => [],
            'without_excerpt' => [],
            'without_category' => [],
            'images_without_alt' => [],
            'broken' => [],
            'external' => 0,
        ];

        foreach ($rows as $row) {
            $item = ['id' => (int) $row['id'], 'title' => (string) $row['title'], 'slug' => (string) $row['slug']];

            $hasCover = !empty($row['cover_id']) || PostContent::firstContentImage($row['content_json'] ?? null) !== null;
            if (!$hasCover) {
                $report['without_cover'][] = $item;
            }

            if (trim((string) ($row['excerpt'] ?? '')) === '') {
                $report['without_excerpt'][] = $item;
            }

            if (!isset($categories[(int) $row['id']])) {
                $report['without_category'][] = $item;
            }

            $noAlt = $this->imagesWithoutAlt((string) ($row['content_json'] ?? ''));
            if ($noAlt > 0) {
                $report['images_without_alt'][] = $item + ['count' => $noAlt];
            }

            foreach ($this->links((string) ($row['content_json'] ?? '')) as $link) {
                if ($link['external']) {
                    $report['external']++;

                    continue;
                }

                $reason = $this->checkInternal($link['url'], $slugs);
                if ($reason !== null) {
                    $report['broken'][] = $item + ['url' => $link['url'], 'reason' => $reason];
                }
            }
        }

        return $report;
    }

    /** Сколько картинок в тексте без alt (или с пустым alt). */
    private function imagesWithoutAlt(string $contentJson): int
    {
        $html = PostContent::contentHtml(['content_json' => $contentJson]);

        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $count = 0;
        foreach ($doc->getElementsByTagName('img') as $img) {
            if (trim($img->getAttribute('alt')) === '') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Ссылки из содержимого записи.
     *
     * @return array<int, array{url:string, external:bool}>
     */
    private function links(string $contentJson): array
    {
        $html = PostContent::contentHtml(['content_json' => $contentJson]);

        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $links = [];
        foreach ($doc->getElementsByTagName('a') as $node) {
            $href = trim($node->getAttribute('href'));
            if ($href === '' || str_starts_with($href, '#') || str_starts_with($href, 'mailto:')) {
                continue;
            }

            $external = (bool) preg_match('#^https?://#i', $href);
            if ($external && parse_url($href, PHP_URL_HOST) === parse_url((string) ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
                $external = false;
            }

            $links[] = ['url' => $href, 'external' => $external];
        }

        return $links;
    }

    /**
     * Проверка внутренней ссылки: null — всё в порядке, иначе причина.
     *
     * @param array<string, true> $slugs
     */
    private function checkInternal(string $url, array $slugs): ?string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
        $path = '/' . ltrim($path, '/');

        if (in_array($path, self::STATIC_PATHS, true)) {
            return null;
        }

        if (str_starts_with($path, '/uploads/')) {
            $file = dirname(__DIR__, 3) . '/public' . $path;

            return is_file($file) ? null : 'файл не найден';
        }

        $parts = array_values(array_filter(explode('/', $path), static fn (string $p): bool => $p !== ''));

        if ($parts === []) {
            return null;
        }

        $first = $parts[0];

        if (in_array($first, ['category', 'tag'], true)) {
            if (!isset($parts[1])) {
                return 'пустая ссылка на термин';
            }

            return Taxonomy::findBySlug($first === 'category' ? 'category' : 'tag', $parts[1]) === null
                ? 'таксономия не найдена'
                : null;
        }

        if (isset($slugs[$first]) && count($parts) === 1) {
            return null;
        }

        return 'запись не найдена';
    }
}
