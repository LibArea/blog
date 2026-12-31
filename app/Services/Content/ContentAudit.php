<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Models\EntryContent;
use App\Models\EntryQuery;
use App\Models\EntryStats;
use App\Models\Taxonomy;

/**
 * Отчёт по качеству контента: чего не хватает записям и куда ведут
 * битые внутренние ссылки.
 *
 * Только чтение: ничего не исправляет, чтобы не портить авторский текст.
 */
final class ContentAudit
{
    public function __construct(
        private readonly EntryStats $stats,
        private readonly Taxonomy $taxonomy,
        private readonly EntryQuery $entryQuery,
        private readonly EntryContent $entryContent,
    ) {
    }

    /** Служебные адреса, которые существуют всегда. */
    private const STATIC_PATHS = [
        '', '/', '/archive', '/search', '/categories', '/feed', '/sitemap.xml', '/robots.txt',
    ];

    /**
     * @return array{
     *     total:int,
     *     without_cover:array<int,array{id:int,title:string,slug:string,locale:string,admin_url:string}>,
     *     without_excerpt:array<int,array{id:int,title:string,slug:string,locale:string,admin_url:string}>,
     *     without_category:array<int,array{id:int,title:string,slug:string,locale:string,admin_url:string}>,
     *     images_without_alt:array<int,array{id:int,title:string,slug:string,locale:string,admin_url:string,count:int}>,
     *     broken:array<int,array{id:int,title:string,slug:string,locale:string,admin_url:string,url:string,reason:string}>,
     *     external:int
     * }
     */
    public function report(): array
    {
        $rows = $this->stats->publishedForAudit();

        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);

        $categories = [];
        if ($ids !== []) {
            $categories = $this->taxonomy->categoryForPosts($ids);
        }

        $slugs = $this->entryQuery->publishedSlugs();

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
            $type = (string) ($row['type'] ?? 'post');
            $id = (int) $row['id'];
            $item = [
                'id' => $id,
                'title' => (string) $row['title'],
                'slug' => (string) $row['slug'],
                'locale' => (string) ($row['locale'] ?? ''),
                'admin_url' => $this->editorUrl($type, $id),
            ];

            $hasCover = !empty($row['cover_id']) || EntryContent::firstContentImage($row['content_json'] ?? null) !== null;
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

    /** Адрес редактора записи по её типу. */
    private function editorUrl(string $type, int $id): string
    {
        return EntryTypes::adminRecordUrl($type, $id);
    }

    /** Сколько картинок в тексте без alt (или с пустым alt). */
    private function imagesWithoutAlt(string $contentJson): int
    {
        $html = $this->entryContent->contentHtml(['content_json' => $contentJson]);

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
        $html = $this->entryContent->contentHtml(['content_json' => $contentJson]);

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

            return $this->taxonomy->findBySlug($first === 'category' ? 'category' : 'tag', $parts[1]) === null
                ? 'таксономия не найдена'
                : null;
        }

        // Списки публичных типов (например, /questions) существуют всегда.
        foreach (\App\Services\Content\EntryTypes::publicTypes() as $config) {
            $listRoute = trim((string) ($config['list_route'] ?? ''), '/');
            if ($listRoute !== '' && trim($path, '/') === $listRoute) {
                return null;
            }
        }

        // Маршрут записи разбираем через типы: {slug}, /questions/{slug} и др.
        $parsed = \App\Services\EditorJs\EntryLinkResolver::parse($url);
        if ($parsed !== null && isset($slugs[$parsed['slug']])) {
            return null;
        }

        return 'запись не найдена';
    }
}
