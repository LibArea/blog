<?php

declare(strict_types=1);

namespace Plugins\FrontendPosts\Concerns;

use App\Models\Taxonomy;
use App\Services\Content\EntryAccess;

/**
 * Форма публикации с фронта: разбор запроса, значения полей и форматы для редактора.
 */
trait PublishFormTrait
{
    /**
     * @param array<string, mixed> $post
     * @return array{title:string,slug:string,excerpt:string,status:string,category_id:int,tags:string,cover_id:int,seo_title:string,seo_description:string,published_at:string,co_author_ids:list<int>,price:string,currency:string,is_pinned:bool,comments_closed:bool,visibility:string}
     */
    private function formFromPost(array $post): array
    {
        $categoryId = 0;
        $tags = [];

        foreach ($this->container->taxonomy()->forPostAllTypes((int) ($post['id'] ?? 0)) as $row) {
            if ((string) ($row['taxonomy'] ?? '') === Taxonomy::CATEGORY) {
                $categoryId = (int) ($row['id'] ?? 0);
            } else {
                $tags[] = (string) ($row['name'] ?? '');
            }
        }

        return [
            'title' => (string) ($post['title'] ?? ''),
            'slug' => (string) ($post['slug'] ?? ''),
            'excerpt' => (string) ($post['excerpt'] ?? ''),
            'status' => (string) ($post['status'] ?? 'draft') === 'published' ? 'published' : 'draft',
            'category_id' => $categoryId,
            'tags' => implode(', ', $tags),
            'cover_id' => (int) ($post['cover_id'] ?? 0),
            'seo_title' => (string) ($post['seo_title'] ?? ''),
            'seo_description' => (string) ($post['seo_description'] ?? ''),
            'published_at' => $this->datetimeLocal((string) ($post['published_at'] ?? '')),
            'co_author_ids' => array_map(
                static fn (array $row): int => (int) $row['id'],
                $this->container->entryAuthor()->forPost((int) ($post['id'] ?? 0))
            ),
            'price' => $this->priceInput((int) ($post['price'] ?? 0)),
            'currency' => (string) ($post['currency'] ?? 'RUB'),
            'is_pinned' => (int) ($post['is_pinned'] ?? 0) === 1,
            'comments_closed' => (int) ($post['comments_closed'] ?? 0) === 1,
            'visibility' => EntryAccess::normalizeVisibility((string) ($post['visibility'] ?? EntryAccess::PUBLIC)),
        ];
    }

    private function hasPostPassword(int $postId): bool
    {
        if ($postId < 1) {
            return false;
        }

        try {
            return $this->container->entryAdminQuery()->passwordHash($postId) !== '';
        } catch (\Throwable) {
            return false;
        }
    }

    private function priceInput(int $kopeks): string
    {
        if ($kopeks < 1) {
            return '';
        }

        return rtrim(rtrim(number_format($kopeks / 100, 2, '.', ''), '0'), '.');
    }

    /**
     * Данные формы и начальный JSON редактора из входных полей.
     *
     * @param array{title:string,slug:string,excerpt:string,status:string,category_id:int,tags:string,content_json:string,cover_id?:int,seo_title:string,seo_description:string,published_at:string,co_author_ids:list<int>,is_pinned:bool,comments_closed:bool,price?:int,currency?:string,visibility?:string,password?:string,remove_password?:bool} $input
     * @return array{form: array{title:string,slug:string,excerpt:string,status:string,category_id:int,tags:string,cover_id:int,seo_title:string,seo_description:string,published_at:string,co_author_ids:list<int>,price:string,currency:string,is_pinned:bool,comments_closed:bool,visibility:string}, initial_json:string, cover_url:string}
     */
    private function formState(array $input): array
    {
        $price = $input['price'] ?? 0;

        return [
            'form' => [
                'title' => $input['title'],
                'slug' => $input['slug'],
                'excerpt' => $input['excerpt'],
                'status' => $input['status'],
                'category_id' => $input['category_id'],
                'tags' => $input['tags'],
                'cover_id' => $input['cover_id'] ?? 0,
                'seo_title' => $input['seo_title'],
                'seo_description' => $input['seo_description'],
                'published_at' => $this->datetimeLocal($input['published_at']),
                'co_author_ids' => $input['co_author_ids'],
                'price' => $price >= 0 ? $this->priceInput($price) : '',
                'currency' => $input['currency'] ?? 'RUB',
                'is_pinned' => $input['is_pinned'],
                'comments_closed' => $input['comments_closed'],
                'visibility' => $input['visibility'] ?? 'public',
            ],
            'initial_json' => $this->initialJson($input['content_json']),
            'cover_url' => $this->coverUrl($input['cover_id'] ?? 0),
        ];
    }

    /** @param array<string, mixed> $row */
    private function isScheduledRow(array $row): bool
    {
        $publishedAt = (string) ($row['published_at'] ?? '');
        if ($publishedAt === '') {
            return false;
        }

        $timestamp = strtotime($publishedAt);

        return $timestamp !== false && $timestamp > time();
    }

    private function datetimeLocal(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? '' : date('Y-m-d\TH:i', $timestamp);
    }

    private function coverUrlFromPath(string $path): string
    {
        $path = trim($path);

        return $path === '' ? '' : '/' . ltrim($path, '/');
    }

    private function coverUrl(int $coverId): string
    {
        if ($coverId < 1) {
            return '';
        }

        $media = $this->container->media()->find($coverId);

        return $this->coverUrlFromPath((string) ($media['path'] ?? ''));
    }

    /** @return array{title:string,slug:string,excerpt:string,status:string,category_id:int,tags:string,content_json:string,cover_id?:int,seo_title:string,seo_description:string,published_at:string,co_author_ids:list<int>,is_pinned:bool,comments_closed:bool,price?:int,currency?:string,visibility?:string,password?:string,remove_password?:bool} */
    private function inputFromRequest(): array
    {
        $request = $this->request();
        $rawContent = $request->post('content_json')->value();
        $raw = static function (string $field) use ($request): string {
            $value = $request->post($field)->value();

            return is_scalar($value) ? (string) $value : '';
        };
        $rawCoAuthors = $request->post('co_authors')->value();
        $coAuthorIds = is_array($rawCoAuthors)
            ? array_values(array_unique(array_filter(
                array_map('intval', $rawCoAuthors),
                static fn (int $id): bool => $id > 0
            )))
            : [];

        $input = [
            // Обычный текст читаем без HTML-преобразования: экранирует шаблон.
            'title' => trim($raw('title')),
            'slug' => trim($raw('slug')),
            'excerpt' => trim($raw('excerpt')),
            'status' => $raw('status') === 'published' ? 'published' : 'draft',
            'category_id' => $request->post('category_id')->asPositiveInt(),
            'tags' => trim($raw('tags')),
            'content_json' => is_string($rawContent) ? trim($rawContent) : '',
            'seo_title' => trim($raw('seo_title')),
            'seo_description' => trim($raw('seo_description')),
            'published_at' => trim($raw('published_at')),
            'co_author_ids' => $coAuthorIds,
            'is_pinned' => $raw('is_pinned') === '1',
            'comments_closed' => $raw('comments_closed') === '1',
        ];

        // Поле обложки приходит только при праве на медиатеку. Его отсутствие
        // означает «не менять», а пустое значение — явное снятие обложки.
        if ($request->post('cover_id')->value() !== null) {
            $input['cover_id'] = $request->post('cover_id')->asPositiveInt();
        }

        // Поля, которых нет в запросе, не трогаем: так старые клиенты и тесты
        // сохраняют цену, валюту и видимость, а пустое поле цены в форме — 0.
        if ($request->post('price')->value() !== null) {
            $input['price'] = EntryAccess::parsePriceInput($raw('price')) ?? -1;
        }
        if ($request->post('currency')->value() !== null) {
            $input['currency'] = trim($raw('currency')) !== '' ? trim($raw('currency')) : 'RUB';
        }
        if ($request->post('visibility')->value() !== null) {
            $rawVisibility = $raw('visibility');
            $input['visibility'] = $rawVisibility !== '' ? $rawVisibility : 'public';
            $input['password'] = $raw('password');
            $input['remove_password'] = $raw('remove_password') === '1';
        }

        return $input;
    }

    private function initialJson(string $raw): string
    {
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && isset($decoded['blocks']) && is_array($decoded['blocks'])) {
                $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (is_string($encoded)) {
                    return $encoded;
                }
            }
        }

        return '{"time":0,"blocks":[]}';
    }
}
