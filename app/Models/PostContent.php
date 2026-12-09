<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\EditorJsRenderer;

/**
 * Вычисляемые представления записи: HTML, чистый текст, анонсы, время чтения.
 */
final class PostContent
{
    /**
     * HTML-представление контента поста.
     *
     * Рендерит EditorJS-блоки из content_json через EditorJsRenderer.
     * Если JSON отсутствует, возвращает пустую строку.
     *
     * @param array<string, mixed> $post
     */
    public static function contentHtml(array $post): string
    {
        $raw = $post['content_json'] ?? '';

        if (is_string($raw) && trim($raw) !== '' && str_starts_with(ltrim($raw), '{')) {
            return (new EditorJsRenderer())->render($raw);
        }

        return '';
    }

    /**
     * Время чтения в минутах.
     *
     * Берёт готовое значение из колонки reading_minutes (заполняется при
     * сохранении). Если его нет (например, пост создан до миграции) — считает
     * из content_json фолбэком.
     *
     * @param array<string, mixed> $post
     */
    public static function readingMinutes(array $post): int
    {
        $stored = $post['reading_minutes'] ?? null;
        if ($stored !== null && $stored !== '') {
            return max(1, (int) $stored);
        }

        return self::readingForContent((string) ($post['content_json'] ?? ''));
    }

    /**
     * Чистый текст поста из EditorJS-блоков content_json.
     *
     * Извлекает только данные блоков (text, code, caption, items), без ключей
     * структуры JSON, чтобы поисковой индекс не ловил имена полей типа
     * «header», «paragraph» и т.п.
     */
    public static function plainText(string $rawJson): string
    {
        if (trim($rawJson) === '' || !str_starts_with(ltrim($rawJson), '{')) {
            return '';
        }

        $data = json_decode($rawJson, true);
        if (!is_array($data)) {
            return '';
        }

        $parts = [];
        foreach ((array) ($data['blocks'] ?? []) as $block) {
            $d = is_array($block) ? ($block['data'] ?? []) : [];
            if (!is_array($d)) {
                continue;
            }
            foreach (['text', 'code', 'caption'] as $k) {
                if (!empty($d[$k]) && is_string($d[$k])) {
                    $parts[] = $d[$k];
                }
            }
            if (!empty($d['items']) && is_array($d['items'])) {
                foreach ($d['items'] as $it) {
                    $parts[] = is_array($it)
                        ? (string) ($it['text'] ?? '')
                        : (string) $it;
                }
            }
        }

        return trim(implode("\n", $parts));
    }

    /**
     * Текст для полнотекстового индекса `posts.search_text`:
     * заголовок и чистый текст блоков EditorJS.
     */
    public static function searchableText(string $title, ?string $contentJson): string
    {
        $parts = [];

        $title = trim($title);
        if ($title !== '') {
            $parts[] = $title;
        }

        $text = self::plainText((string) $contentJson);
        if ($text !== '') {
            $parts[] = $text;
        }

        return trim(implode("\n", $parts));
    }

    /**
     * Путь первой картинки из текста поста (EditorJS-блок image) или null.
     *
     * Используется для карточки на главной: если у поста нет обложки (cover_id),
     * берём первую вставленную в текст картинку.
     */
    public static function firstContentImage(?string $rawJson): ?string
    {
        if (!is_string($rawJson) || trim($rawJson) === '' || !str_starts_with(ltrim($rawJson), '{')) {
            return null;
        }

        $data = json_decode($rawJson, true);
        if (!is_array($data) || !isset($data['blocks']) || !is_array($data['blocks'])) {
            return null;
        }

        foreach ($data['blocks'] as $block) {
            if (!is_array($block) || ($block['type'] ?? '') !== 'image') {
                continue;
            }
            $d = is_array($block['data'] ?? null) ? $block['data'] : [];
            $url = (string) ($d['file']['url'] ?? $d['url'] ?? $d['file_url'] ?? '');
            if ($url !== '') {
                return $url;
            }
        }

        return null;
    }

    /**
     * Анонс для карточки: использует заданный excerpt, а если его нет —
     * первые символы чистого текста поста, обрезанные по границе слова (~170 знаков).
     *
     * @param array<string, mixed> $post
     */
    public static function cardExcerpt(array $post): string
    {
        $excerpt = self::cleanText((string) ($post['excerpt'] ?? ''));
        if ($excerpt !== '') {
            return $excerpt;
        }

        $text = self::cleanText(self::plainText((string) ($post['content_json'] ?? '')));
        if ($text === '') {
            return '';
        }

        if (mb_strlen($text) <= 170) {
            return $text;
        }

        $cut = mb_substr($text, 0, 170);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > 0) {
            $cut = mb_substr($cut, 0, $space);
        }

        return rtrim($cut, " \t\n\r\0\x0B,.;:!?-") . '…';
    }

    /**
     * Текст для вывода: раскодированные HTML-сущности и обычные пробелы
     * вместо неразрывных. Иначе в анонсах видно «&nbsp;».
     */
    private static function cleanText(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\u{00A0}", "\xE2\x80\xAF"], ' ', $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * Время чтения в минутах по чистому тексту контента (~180 слов/мин).
     */
    public static function readingForContent(?string $contentJson): int
    {
        $text = self::plainText((string) $contentJson);

        if ($text === '') {
            return 1;
        }

        preg_match_all('/[\p{L}\p{N}]+/u', $text, $m);

        return max(1, (int) ceil(count($m[0]) / 180));
    }

    /**
     * Дополнить список постов вычисляемыми полями: reading, category_name, category_slug.
     *
     * @param array<int, array<string, mixed>> $posts
     * @return array<int, array<string, mixed>>
     */
    public static function decorate(array $posts): array
    {
        if ($posts === []) {
            return $posts;
        }

        $ids = array_map(static fn (array $p): int => (int) $p['id'], $posts);
        $categories = Taxonomy::categoryForPosts($ids);
        $tags = Taxonomy::tagsForPosts($ids);
        $comments = Comment::countApprovedForPosts($ids);
        $reactions = \App\Models\Reaction::countsForTargets('post', $ids);

        foreach ($posts as &$post) {
            $post['reading'] = self::readingMinutes($post);
            if (array_key_exists('excerpt', $post)) {
                $post['excerpt'] = self::cleanText((string) $post['excerpt']);
            }
            $category = $categories[(int) $post['id']] ?? null;
            $post['category_name'] = $category['name'] ?? null;
            $post['category_slug'] = $category['slug'] ?? null;
            $post['cover_image'] = !empty($post['cover_path'])
                ? $post['cover_path']
                : self::firstContentImage($post['content_json'] ?? null);
            // Короткий анонс для карточек не затирает настоящий excerpt,
            // который выводится лидом на странице записи.
            $post['card_excerpt'] = self::cardExcerpt($post);
            $post['tags'] = $tags[(int) $post['id']] ?? [];
            $post['comments_count'] = $comments[(int) $post['id']] ?? 0;
            $post['reactions_count'] = array_sum($reactions[(int) $post['id']] ?? []);
        }
        unset($post);

        return $posts;
    }
}
