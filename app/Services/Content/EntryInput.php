<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Models\Entry;
use App\Models\EntryAdminQuery;
use App\Models\Media;
use App\Models\Taxonomy;

/**
 * Проверка и нормализация полей записи для сервисов создания и редактирования.
 *
 * Возвращает ошибки кодами, чтобы вызывающий код мог показать их на своём языке
 * и в своём интерфейсе (админка, фронт, плагин).
 */
final class EntryInput
{
    public function __construct(
        private readonly EditorJsSanitizer $sanitizer,
        private readonly Entry $entry,
        private readonly EntryAdminQuery $entryAdminQuery,
        private readonly Media $media,
        private readonly Taxonomy $taxonomy,
    ) {
    }

    public const MAX_TITLE = 200;
    public const MAX_EXCERPT = 500;
    public const MAX_TAGS = 10;
    public const MAX_TAG_LENGTH = 50;
    public const MAX_SEO_TITLE = 191;
    public const MAX_SEO_DESCRIPTION = 255;

    /**
     * @param array<string, mixed> $input title, slug, excerpt, content_json, status, category_id, tags,
     *                                    cover_id, seo_title, seo_description, published_at,
     *                                    visibility, password, remove_password, price, currency
     * @return array{ok: bool, errors: list<string>, data: ?array{
     *     type: string, status: string, visibility: string, password_hash: ?string,
     *     price: int, currency: string, title: string, slug: string, excerpt: ?string,
     *     content_json: string, category_id: ?int, tags: list<string>, cover_id: ?int,
     *     seo_title: ?string, seo_description: ?string, published_at: ?string
     * }}
     */
    public function prepare(array $input, ?int $excludeId = null, ?string $locale = null): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        $excerpt = mb_substr(trim((string) ($input['excerpt'] ?? '')), 0, self::MAX_EXCERPT);
        $status = (string) ($input['status'] ?? 'draft') === 'published' ? 'published' : 'draft';
        $rawContent = is_string($input['content_json'] ?? null) ? trim((string) $input['content_json']) : '';

        $errors = [];
        if ($title === '') {
            $errors[] = 'title_required';
        } elseif (mb_strlen($title) > self::MAX_TITLE) {
            $errors[] = 'title_too_long';
        }

        $checked = $this->sanitizer->sanitizeChecked($rawContent);
        if ($checked['json'] === null) {
            $errors[] = self::contentErrorCode($checked['error']);
        }

        $seoTitle = trim((string) ($input['seo_title'] ?? ''));
        if ($seoTitle !== '' && mb_strlen($seoTitle) > self::MAX_SEO_TITLE) {
            $errors[] = 'seo_title_too_long';
        }

        $seoDescription = trim((string) ($input['seo_description'] ?? ''));
        if ($seoDescription !== '' && mb_strlen($seoDescription) > self::MAX_SEO_DESCRIPTION) {
            $errors[] = 'seo_description_too_long';
        }

        $coverId = $this->coverId($input['cover_id'] ?? null, $errors);
        $publishedAt = self::publishedAt($input['published_at'] ?? null, $status, $errors);

        $rawPrice = $input['price'] ?? 0;
        $price = is_numeric($rawPrice) ? (int) $rawPrice : -1;
        if ($price < 0 || $price > EntryAccess::MAX_PRICE || ($price > 0 && $price < EntryAccess::MIN_PRICE)) {
            $errors[] = 'price_invalid';
        }
        $currency = EntryAccess::normalizeCurrency((string) ($input['currency'] ?? 'RUB'));
        $visibility = EntryAccess::normalizeVisibility((string) ($input['visibility'] ?? EntryAccess::PUBLIC));
        $passwordHash = $this->passwordHash($input, $visibility, $excludeId, $errors);

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'data' => null];
        }

        $slugInput = trim((string) ($input['slug'] ?? ''));

        return [
            'ok' => true,
            'errors' => [],
            'data' => [
                'type' => 'post',
                'status' => $status,
                'visibility' => $visibility,
                'password_hash' => $passwordHash,
                'price' => max(0, $price),
                'currency' => $currency,
                'title' => $title,
                'slug' => $this->entry->uniqueSlug($slugInput !== '' ? $slugInput : $title, $excludeId, $locale),
                'excerpt' => $excerpt !== '' ? $excerpt : null,
                'content_json' => (string) $checked['json'],
                'category_id' => $this->categoryId($input['category_id'] ?? null),
                'tags' => self::parseTags($input['tags'] ?? ''),
                'cover_id' => $coverId,
                'seo_title' => $seoTitle !== '' ? $seoTitle : null,
                'seo_description' => $seoDescription !== '' ? $seoDescription : null,
                'published_at' => $publishedAt,
            ],
        ];
    }

    /**
     * Нормализовать выбранных соавторов из входа: только положительные id,
     * без повторов, в исходном порядке.
     *
     * @param array<string, mixed> $input
     * @return list<int>
     */
    public static function coAuthorIds(array $input): array
    {
        $raw = $input['co_author_ids'] ?? null;
        if (!is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('intval', $raw),
            static fn (int $id): bool => $id > 0
        )));
    }

    /**
     * Пароль записи: новый пароль заменяет прежний, пустой — сохраняет существующий.
     *
     * @param array<string, mixed> $input
     * @param list<string> $errors
     */
    private function passwordHash(array $input, string $visibility, ?int $excludeId, array &$errors): ?string
    {
        if ($visibility !== EntryAccess::PASSWORD) {
            return null;
        }

        $existing = '';
        if ($excludeId !== null && $excludeId > 0) {
            try {
                $existing = (string) $this->entryAdminQuery->passwordHash($excludeId);
            } catch (\Throwable) {
                $existing = '';
            }
        }

        $new = is_scalar($input['password'] ?? null) ? trim((string) $input['password']) : '';
        $remove = (bool) ($input['remove_password'] ?? false);
        $hash = null;

        if (!$remove && $new !== '') {
            $hash = password_hash($new, PASSWORD_DEFAULT);
        } elseif (!$remove && $existing !== '') {
            $hash = $existing;
        }

        if ($hash === null) {
            $errors[] = 'password_required';

            return null;
        }

        return $hash;
    }

    /** @param list<string> $errors */
    private function coverId(mixed $raw, array &$errors): ?int
    {
        $id = (int) $raw;
        if ($id < 1) {
            return null;
        }

        if ($this->media->find($id) === null) {
            $errors[] = 'cover_not_found';

            return null;
        }

        return $id;
    }

    /** @param list<string> $errors */
    private static function publishedAt(mixed $raw, string $status, array &$errors): ?string
    {
        if ($status !== 'published') {
            return null;
        }

        $value = trim((string) $raw);
        if ($value === '') {
            // Пустая дата у опубликованной записи — «сейчас» (дату поставит БД)
            // или сохранение прежней даты при обновлении.
            return null;
        }

        $timestamp = strtotime($value);
        if ($timestamp === false) {
            $errors[] = 'published_at_invalid';

            return null;
        }

        return date('Y-m-d H:i:s', $timestamp);
    }

    private static function contentErrorCode(?string $code): string
    {
        return match ($code) {
            'too_big' => 'content_too_big',
            'too_many_blocks' => 'content_too_many_blocks',
            'no_blocks' => 'content_no_blocks',
            'invalid' => 'content_invalid',
            default => 'content_empty',
        };
    }

    private function categoryId(mixed $raw): ?int
    {
        $id = (int) $raw;
        if ($id < 1) {
            return null;
        }

        $category = $this->taxonomy->find($id);

        return $category !== null && (string) ($category['taxonomy'] ?? '') === Taxonomy::CATEGORY
            ? $id
            : null;
    }

    /** @return list<string> */
    private static function parseTags(mixed $raw): array
    {
        $items = is_array($raw) ? $raw : explode(',', (string) $raw);
        $tags = [];
        $seen = [];

        foreach ($items as $item) {
            if (!is_scalar($item)) {
                continue;
            }

            $tag = mb_substr(trim((string) $item), 0, self::MAX_TAG_LENGTH);
            $slug = $tag !== '' ? Entry::makeSlug($tag) : '';
            if ($tag === '' || $slug === '' || isset($seen[$slug])) {
                continue;
            }

            $seen[$slug] = true;
            $tags[] = $tag;
            if (count($tags) >= self::MAX_TAGS) {
                break;
            }
        }

        return $tags;
    }
}
