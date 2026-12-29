<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Hooks\Hooks;
use App\Bootstrap\BaseContainer;
use App\Services\Content\InlineHtml;
use App\Services\Content\EntryAccess;
use App\Services\EditorJsRenderer;
use App\Services\Feed\FeedVisibility;
use App\Services\Hooks\HookManager;

/**
 * Вычисляемые представления записи: HTML, чистый текст, анонсы, время чтения.
 */
final class EntryContent
{
    /** Хуки для тестов; в обычной работе берутся из контейнера при первом обращении. */
    private static ?HookManager $hooks = null;

    /** Подменить менеджер хуков (тесты). null возвращает контейнерный вариант. */
    public static function useHooks(?HookManager $hooks): void
    {
        self::$hooks = $hooks;
    }

    /**
     * Менеджер хуков или null, если контейнер ещё не поднят (юнит-тесты).
     *
     * Без хуков decorate обязан работать как раньше, поэтому отсутствие
     * контейнера не ошибка, а штатная ветка.
     */
    private static function hooks(): ?HookManager
    {
        if (self::$hooks !== null) {
            return self::$hooks;
        }

        try {
            return BaseContainer::instance()->hooks();
        } catch (\Throwable) {
            return null;
        }
    }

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
        $data = self::decodeContent($rawJson);

        return $data !== null ? self::plainTextFromData($data) : '';
    }

    /**
     * Разобрать content_json один раз для вычисляемых полей карточки.
     *
     * @return array<string, mixed>|null
     */
    private static function decodeContent(?string $rawJson): ?array
    {
        if (!is_string($rawJson) || trim($rawJson) === '' || !str_starts_with(ltrim($rawJson), '{')) {
            return null;
        }

        $data = json_decode($rawJson, true);

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function plainTextFromData(array $data): string
    {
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

        $text = self::cleanText(self::plainText((string) $contentJson));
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
        $data = self::decodeContent($rawJson);

        return $data !== null ? self::firstContentImageFromData($data) : null;
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private static function firstContentImageFromData(?array $data): ?string
    {
        if ($data === null || !isset($data['blocks']) || !is_array($data['blocks'])) {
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
     * @param string|null $plainText уже извлечённый чистый текст content_json (чтобы не разбирать JSON повторно)
     */
    public static function cardExcerpt(array $post, ?string $plainText = null): string
    {
        $excerpt = self::cleanText((string) ($post['excerpt'] ?? ''));
        if ($excerpt !== '') {
            return self::filterExcerpt($excerpt, $post);
        }

        if (EntryAccess::requiresPurchase($post)) {
            return '';
        }

        $text = self::cleanText($plainText ?? self::plainText((string) ($post['content_json'] ?? '')));
        if ($text === '') {
            return '';
        }

        if (mb_strlen($text) <= 170) {
            return self::filterExcerpt($text, $post);
        }

        $cut = mb_substr($text, 0, 170);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > 0) {
            $cut = mb_substr($cut, 0, $space);
        }

        return self::filterExcerpt(rtrim($cut, " \t\n\r\0\x0B,.;:!?-") . '…', $post);
    }

    /**
     * Прогнать анонс через фильтр post.excerpt.
     *
     * @param array<string, mixed> $post
     */
    private static function filterExcerpt(string $excerpt, array $post): string
    {
        $hooks = self::hooks();

        return $hooks === null
            ? $excerpt
            : (string) $hooks->applyFilters(Hooks::FILTER_POST_EXCERPT, $excerpt, $post);
    }

    /**
     * Анонс с сохранённой разметкой: жирный, курсив и прочее из белого списка.
     *
     * Для ленты карточек. В description и API уходит чистый текстовый
     * cardExcerpt — там теги не нужны.
     *
     * @param array<string, mixed> $post
     * @param string|null $plainText уже извлечённый чистый текст content_json (чтобы не разбирать JSON повторно)
     */
    public static function cardExcerptHtml(array $post, ?string $plainText = null): string
    {
        $excerpt = trim((string) ($post['excerpt'] ?? ''));
        $source = $excerpt !== ''
            ? $excerpt
            : ($plainText ?? self::plainText((string) ($post['content_json'] ?? '')));

        return InlineHtml::excerpt($source, 170);
    }

    /**
     * Текст для вывода: раскодированные HTML-сущности, обычные пробелы
     * вместо неразрывных и без разметки.
     *
     * EditorJS хранит внутриабзацное форматирование тегами (`<b>`, `<i>`, `<a>`),
     * поэтому перед обрезкой анонса их нужно снять: иначе в ленте видно
     * «<b>EMOM</b>», а не жирное слово.
     */
    private static function cleanText(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/<br\s*\/?>/iu', ' ', $text) ?? $text;
        $text = strip_tags($text);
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
     * Дополнить список постов вычисляемыми полями: reading, category_name, category_slug, category_color.
     *
     * Также выставляет пометку видимости: парольная запись попадает в ленту
     * всех посетителей, но без анонса и обложки, пока её не открыли (is_locked).
     *
     * @param array<int, array<string, mixed>> $posts
     * @param array<string, mixed>|null $viewer null — текущий посетитель
     * @return array<int, array<string, mixed>>
     */
    public static function decorate(array $posts, ?array $viewer = null): array
    {
        if ($posts === []) {
            return $posts;
        }

        $viewer ??= FeedVisibility::viewer();

        $ids = array_map(static fn (array $p): int => (int) $p['id'], $posts);
        $categories = BaseContainer::instance()->taxonomy()->categoryForPosts($ids);
        $tags = BaseContainer::instance()->taxonomy()->tagsForPosts($ids);
        $comments = BaseContainer::instance()->comment()->countApprovedForPosts($ids);
        $reactions = BaseContainer::instance()->reaction()->countsForTargets('post', $ids);
        // Метаданные плагинов: одна выборка на страницу ленты.
        $meta = BaseContainer::instance()->entryMeta()->forPosts($ids);
        $coAuthors = BaseContainer::instance()->entryAuthor()->forPosts($ids);
        $authorAvatars = BaseContainer::instance()->userQuery()->avatarPathsForIds(
            array_map(static fn (array $p): int => (int) ($p['author_id'] ?? 0), $posts)
        );

        foreach ($posts as &$post) {
            $post['reading'] = self::readingMinutes($post);
            $post['meta'] = $meta[(int) $post['id']] ?? [];
            $post['co_authors'] = $coAuthors[(int) $post['id']] ?? [];
            $post['author_avatar_path'] = $authorAvatars[(int) ($post['author_id'] ?? 0)] ?? null;
            // Адрес зависит от типа: у вопроса свой префикс, у записи — корень.
            $post['type'] = (string) ($post['type'] ?? 'post');
            $post['url'] = \App\Services\Content\EntryTypes::url((string) $post['type'], (string) $post['slug']);
            if (array_key_exists('excerpt', $post)) {
                $post['excerpt'] = self::cleanText((string) $post['excerpt']);
            }
            $category = $categories[(int) $post['id']] ?? null;
            $post['category_name'] = $category['name'] ?? null;
            $post['category_slug'] = $category['slug'] ?? null;
            $post['category_color'] = $category['color'] ?? null;

            $visibility = EntryAccess::normalizeVisibility((string) ($post['visibility'] ?? EntryAccess::PUBLIC));
            $locked = !self::canViewForFeed($post, $visibility, $viewer);
            $post['visibility'] = $visibility;
            $post['is_locked'] = $locked;
            $post['visibility_marker'] = in_array(
                $visibility,
                [EntryAccess::PASSWORD, EntryAccess::MEMBERS, EntryAccess::PRIVATE],
                true
            ) ? $visibility : '';
            $post['visibility_label_key'] = 'post.visibility_' . $visibility;

            if ($locked) {
                // Текст и обложка закрытой записи не должны светиться в ленте.
                $post['excerpt'] = '';
                $post['cover_image'] = null;
                $post['card_excerpt'] = '';
                $post['card_excerpt_html'] = '';
            } else {
                // Один разбор content_json на запись: обложка и оба анонса
                // используют уже декодированные блоки, а не разбирают JSON заново.
                $needsCover = empty($post['cover_path']) && !EntryAccess::requiresPurchase($post);
                // excerpt выше уже очищен cleanText(), поэтому пустой анонс — пустая строка.
                $needsPlain = trim((string) ($post['excerpt'] ?? '')) === '';
                $content = ($needsCover || $needsPlain)
                    ? self::decodeContent(isset($post['content_json']) ? (string) $post['content_json'] : null)
                    : null;
                $plainText = $needsPlain ? ($content !== null ? self::plainTextFromData($content) : '') : null;

                $post['cover_image'] = !empty($post['cover_path'])
                    ? $post['cover_path']
                    : (EntryAccess::requiresPurchase($post) ? null : self::firstContentImageFromData($content));
                // Короткий анонс для карточек не затирает настоящий excerpt,
                // который выводится лидом на странице записи.
                $post['card_excerpt'] = self::cardExcerpt($post, $plainText);
                $post['card_excerpt_html'] = self::cardExcerptHtml($post, $plainText);
            }
            $post['tags'] = $tags[(int) $post['id']] ?? [];
            $post['comments_count'] = $comments[(int) $post['id']] ?? 0;
            $post['reactions_count'] = array_sum($reactions[(int) $post['id']] ?? []);
        }
        unset($post);

        return $posts;
    }

    /**
     * Можно ли раскрывать содержимое записи этому зрителю.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed>|null $viewer
     */
    private static function canViewForFeed(array $post, string $visibility, ?array $viewer): bool
    {
        if ($visibility === EntryAccess::PUBLIC || $visibility === EntryAccess::UNLISTED) {
            return true;
        }

        try {
            return EntryAccess::canView($post, $viewer);
        } catch (\Throwable) {
            return false;
        }
    }
}
