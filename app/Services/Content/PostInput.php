<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Models\Post;
use App\Models\Taxonomy;

/**
 * Проверка и нормализация полей записи для сервисов создания и редактирования.
 *
 * Возвращает ошибки кодами, чтобы вызывающий код мог показать их на своём языке
 * и в своём интерфейсе (админка, фронт, плагин).
 */
final class PostInput
{
    public const MAX_TITLE = 200;
    public const MAX_EXCERPT = 500;
    public const MAX_TAGS = 10;
    public const MAX_TAG_LENGTH = 50;

    /**
     * @param array<string, mixed> $input title, slug, excerpt, content_json, status, category_id, tags
     * @return array{ok: bool, errors: list<string>, data: ?array{
     *     type: string, status: string, title: string, slug: string, excerpt: ?string,
     *     content_json: string, category_id: ?int, tags: list<string>
     * }}
     */
    public static function prepare(array $input, ?int $excludeId = null): array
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

        $checked = (new EditorJsSanitizer())->sanitizeChecked($rawContent);
        if ($checked['json'] === null) {
            $errors[] = self::contentErrorCode($checked['error']);
        }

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
                'title' => $title,
                'slug' => Post::uniqueSlug($slugInput !== '' ? $slugInput : $title, $excludeId),
                'excerpt' => $excerpt !== '' ? $excerpt : null,
                'content_json' => (string) $checked['json'],
                'category_id' => self::categoryId($input['category_id'] ?? null),
                'tags' => self::parseTags($input['tags'] ?? ''),
            ],
        ];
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

    private static function categoryId(mixed $raw): ?int
    {
        $id = (int) $raw;
        if ($id < 1) {
            return null;
        }

        $category = Taxonomy::find($id);

        return $category !== null && (string) ($category['taxonomy'] ?? '') === Taxonomy::CATEGORY
            ? $id
            : null;
    }

    /** @return list<string> */
    private static function parseTags(mixed $raw): array
    {
        $items = is_array($raw) ? $raw : explode(',', (string) $raw);
        $tags = [];

        foreach ($items as $item) {
            if (!is_scalar($item)) {
                continue;
            }

            $tag = mb_substr(trim((string) $item), 0, self::MAX_TAG_LENGTH);
            if ($tag === '' || in_array($tag, $tags, true)) {
                continue;
            }

            $tags[] = $tag;
            if (count($tags) >= self::MAX_TAGS) {
                break;
            }
        }

        return $tags;
    }
}
