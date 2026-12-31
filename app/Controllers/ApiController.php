<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\EntryContent;
use App\Models\Taxonomy;
use App\Services\Cache\PageCache;
use App\Services\Content\EntryAccess;
use App\Services\Http\BinaryResponse;
use App\Services\Http\Url;
use App\Services\Security\Throttle;
use App\Services\Pagination\Paginator;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Read-only API для headless/мобильных сценариев.
 *
 * Отдаёт публичные данные в JSON, без сессии и без записи. Защищён
 * лимитом частоты Throttle. Аутентификация и CSRF здесь не нужны:
 * контент публичный, а API ничего не меняет.
 *
 *   GET /api/posts?page=&limit=   список опубликованных постов
 *   GET /api/post/{slug}          один пост
 *   GET /api/taxonomies           категории и теги
 */
final class ApiController extends Controller
{
    /** Максимум записей на страницу (защита от «дай мне всё»). */
    private const MAX_LIMIT = 50;

    /**
     * Потолок номера страницы: ограничивает OFFSET, иначе `?page=100000000`
     * заставляет MySQL перебирать миллионы строк.
     */
    private const MAX_PAGE = 1000;

    /** Лимит запросов с одного IP за окно. */
    private const RATE_LIMIT = 60;
    private const RATE_WINDOW = 60;

    /** Список постов. */
    public function posts(): string
    {
        PageCache::disable();
        if (!$this->throttle('posts')) {
            return $this->error(429, 'Too many requests');
        }

        $page = min(self::MAX_PAGE, max(1, $this->request()->get('page')?->asPositiveInt() ?? 1));
        $limit = Paginator::clampLimit((int) ($this->request()->get('limit')?->asPositiveInt() ?? 20), 20, self::MAX_LIMIT);
        $offset = ($page - 1) * $limit;

        [$entries, $total] = $this->container->entryQuery()->latestPublishedPage($limit, $offset);

        $items = [];
        $ids = array_map(static fn (array $p): int => (int) ($p['id'] ?? 0), $entries);
        $tagsMap = $this->container->taxonomy()->tagsForPosts($ids);
        $categoriesMap = $this->container->taxonomy()->categoryForPosts($ids);

        foreach ($entries as $entry) {
            $items[] = $this->postSummary(
                $entry,
                $tagsMap[(int) ($entry['id'] ?? 0)] ?? [],
                $categoriesMap[(int) ($entry['id'] ?? 0)] ?? null
            );
        }

        return $this->json([
            'data' => $items,
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'last_page' => Paginator::lastPageFor($total, $limit),
            ],
        ]);
    }

    /** Один пост. */
    public function post(string $slug): string
    {
        PageCache::disable();
        if (!$this->throttle('post')) {
            return $this->error(429, 'Too many requests');
        }

        $entry = $this->container->entryQuery()->findBySlug($slug);
        if ($entry === null) {
            throw new Http404NotFoundException();
        }

        $tags = $this->container->taxonomy()->tagsForPosts([(int) $entry['id']])[(int) $entry['id']] ?? [];
        $category = $this->container->taxonomy()->categoryForPosts([(int) $entry['id']])[(int) $entry['id']] ?? null;

        return $this->json([
            'data' => $this->postDetail($entry, $tags, $category),
        ]);
    }

    /** Категории и теги. */
    public function taxonomies(): string
    {
        PageCache::disable();
        if (!$this->throttle('taxonomies')) {
            return $this->error(429, 'Too many requests');
        }

        $categories = array_map([$this, 'taxonomyItem'], $this->container->taxonomy()->all(Taxonomy::CATEGORY));
        $tags = array_map([$this, 'taxonomyItem'], $this->container->taxonomy()->all(Taxonomy::TAG));

        return $this->json([
            'data' => [
                'categories' => $categories,
                'tags' => $tags,
            ],
        ]);
    }

    // ------------------------------------------------------------------
    // Сериализация.
    // ------------------------------------------------------------------

    /**
     * Краткое представление поста для списка.
     *
     * @param array<string, mixed> $entry
     * @param array<int, array<string, mixed>> $tags
     * @param array{name: string, slug: string}|null $category
     * @return array<string, mixed>
     */
    private function postSummary(array $entry, array $tags, ?array $category = null): array
    {
        return [
            'id' => (int) ($entry['id'] ?? 0),
            'slug' => (string) ($entry['slug'] ?? ''),
            'title' => (string) ($entry['title'] ?? ''),
            'url' => Url::absolute(Url::post((string) ($entry['slug'] ?? ''))),
            'excerpt' => EntryContent::cardExcerpt($entry, null, $this->container->hooks()),
            'cover' => $this->coverUrl($entry),
            'published_at' => $this->iso((string) ($entry['published_at'] ?? '')),
            'category' => $category,
            'tags' => array_map(static fn (array $t): string => (string) ($t['name'] ?? ''), $tags),
            'reading_minutes' => EntryContent::readingMinutes($entry),
            'is_paid' => EntryAccess::requiresPurchase($entry),
        ];
    }

    /**
     * Полное представление поста с HTML-контентом.
     *
     * @param array<string, mixed> $entry
     * @param array<int, array<string, mixed>> $tags
     * @param array{name: string, slug: string}|null $category
     * @return array<string, mixed>
     */
    private function postDetail(array $entry, array $tags, ?array $category = null): array
    {
        $summary = $this->postSummary($entry, $tags, $category);

        return $summary + [
            'content_html' => EntryAccess::requiresPurchase($entry) ? '' : $this->container->entryContent()->contentHtml($entry),
        ];
    }

    /**
     * @param array<string, mixed> $taxonomy
     * @return array<string, mixed>
     */
    private function taxonomyItem(array $taxonomy): array
    {
        return [
            'name' => (string) ($taxonomy['name'] ?? ''),
            'slug' => (string) ($taxonomy['slug'] ?? ''),
            'description' => (string) ($taxonomy['description'] ?? ''),
            'count' => (int) ($taxonomy['cnt'] ?? 0),
            'url' => Url::absolute(Url::term((string) $taxonomy['taxonomy'], (string) ($taxonomy['slug'] ?? ''))),
        ];
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function coverUrl(array $entry): ?string
    {
        $cover = $entry['cover_path'] ?? null;
        if (is_string($cover) && $cover !== '') {
            return Url::absolute($cover);
        }

        return null;
    }

    /** Абсолютный URL обложки поста (если задан). */
    private function iso(string $value): string
    {
        $ts = strtotime($value);

        return $ts === false ? '' : date('c', $ts);
    }

    /** Соблюдать ли rate-limit для действия. */
    private function throttle(string $action): bool
    {
        return $this->container->throttle()->attempt('api:' . $action . ':' . Throttle::ip(), self::RATE_LIMIT, self::RATE_WINDOW);
    }

    /** JSON-ответ и завершение.
     * @param array<string, mixed> $payload
     */
    private function json(array $payload): string
    {
        BinaryResponse::send(
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'application/json; charset=utf-8',
            [
                'Cache-Control' => 'no-store',
                // Сырой JSON в выдаче не нужен: канонический адрес — HTML-страница.
                'X-Robots-Tag' => 'noindex',
            ]
        );
    }

    /** JSON-ответ с кодом ошибки. */
    private function error(int $status, string $message): string
    {
        $this->response()->setStatus($status);

        BinaryResponse::send(
            (string) json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'application/json; charset=utf-8',
            [
                'Cache-Control' => 'no-store',
                'X-Robots-Tag' => 'noindex',
            ]
        );
    }
}
