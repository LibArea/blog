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
     * @param array<string, mixed> $entry
     */
    public static function contentHtml(array $entry): string
    {
        $raw = $entry['content_json'] ?? '';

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
     * @param array<string, mixed> $entry
     */
    public static function readingMinutes(array $entry): int
    {
        $stored = $entry['reading_minutes'] ?? null;
        if ($stored !== null && $stored !== '') {
            return max(1, (int) $stored);
        }

        return self::readingForContent((string) ($entry['content_json'] ?? ''));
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
            foreach (['text', 'code', 'caption', 'content'] as $k) {
                if (!empty($d[$k])) {
                    self::collectBlockText($d[$k], $parts);
                }
            }
            if (!empty($d['items'])) {
                self::collectBlockText($d['items'], $parts);
            }
        }

        return trim(implode("\n", $parts));
    }

    /** @param list<string> $parts */
    private static function collectBlockText(mixed $value, array &$parts): void
    {
        if (is_string($value)) {
            if ($value !== '') {
                $parts[] = $value;
            }

            return;
        }
        if (!is_array($value)) {
            return;
        }

        foreach ($value as $item) {
            self::collectBlockText($item, $parts);
        }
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
     * @param array<string, mixed> $entry
     * @param string|null $plainText уже извлечённый чистый текст content_json (чтобы не разбирать JSON повторно)
     */
    public static function cardExcerpt(array $entry, ?string $plainText = null): string
    {
        $excerpt = self::cleanText((string) ($entry['excerpt'] ?? ''));
        if ($excerpt !== '') {
            return self::filterExcerpt($excerpt, $entry);
        }

        if (EntryAccess::requiresPurchase($entry)) {
            return '';
        }

        $text = self::cleanText($plainText ?? self::plainText((string) ($entry['content_json'] ?? '')));
        if ($text === '') {
            return '';
        }

        if (mb_strlen($text) <= 170) {
            return self::filterExcerpt($text, $entry);
        }

        $cut = mb_substr($text, 0, 170);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > 0) {
            $cut = mb_substr($cut, 0, $space);
        }

        return self::filterExcerpt(rtrim($cut, " \t\n\r\0\x0B,.;:!?-") . '…', $entry);
    }

    /**
     * Прогнать анонс через фильтр post.excerpt.
     *
     * @param array<string, mixed> $entry
     */
    private static function filterExcerpt(string $excerpt, array $entry): string
    {
        $hooks = self::hooks();

        return $hooks === null
            ? $excerpt
            : (string) $hooks->applyFilters(Hooks::FILTER_ENTRY_EXCERPT, $excerpt, $entry);
    }

    /**
     * Анонс с сохранённой разметкой: жирный, курсив и прочее из белого списка.
     *
     * Для ленты карточек. В description и API уходит чистый текстовый
     * cardExcerpt — там теги не нужны.
     *
     * @param array<string, mixed> $entry
     * @param string|null $plainText уже извлечённый чистый текст content_json (чтобы не разбирать JSON повторно)
     */
    public static function cardExcerptHtml(array $entry, ?string $plainText = null): string
    {
        $excerpt = trim((string) ($entry['excerpt'] ?? ''));
        if (EntryAccess::requiresPurchase($entry) && $excerpt === '') {
            return '';
        }
        $source = $excerpt !== ''
            ? $excerpt
            : ($plainText ?? self::plainText((string) ($entry['content_json'] ?? '')));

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
     * @param array<int, array<string, mixed>> $entries
     * @param array<string, mixed>|null $viewer null — текущий посетитель
     * @return array<int, array<string, mixed>>
     */
    public static function decorate(array $entries, ?array $viewer = null): array
    {
        if ($entries === []) {
            return $entries;
        }

        $viewer ??= FeedVisibility::viewer();

        $ids = array_map(static fn (array $p): int => (int) $p['id'], $entries);
        $categories = BaseContainer::instance()->taxonomy()->categoryForPosts($ids);
        $tags = BaseContainer::instance()->taxonomy()->tagsForPosts($ids);
        $comments = BaseContainer::instance()->comment()->countApprovedForPosts($ids);
        $reactions = BaseContainer::instance()->reaction()->countsForTargets('post', $ids);
        // Метаданные плагинов: одна выборка на страницу ленты.
        $meta = BaseContainer::instance()->entryMeta()->forPosts($ids);
        $coAuthors = BaseContainer::instance()->entryAuthor()->forPosts($ids);
        $authorAvatars = BaseContainer::instance()->userQuery()->avatarPathsForIds(
            array_map(static fn (array $p): int => (int) ($p['author_id'] ?? 0), $entries)
        );

        foreach ($entries as &$entry) {
            $entry['reading'] = self::readingMinutes($entry);
            $entry['meta'] = $meta[(int) $entry['id']] ?? [];
            $entry['co_authors'] = $coAuthors[(int) $entry['id']] ?? [];
            $entry['author_avatar_path'] = $authorAvatars[(int) ($entry['author_id'] ?? 0)] ?? null;
            // Адрес зависит от типа: у вопроса свой префикс, у записи — корень.
            $entry['type'] = (string) ($entry['type'] ?? 'post');
            $entry['url'] = \App\Services\Content\EntryTypes::url((string) $entry['type'], (string) $entry['slug']);
            if (array_key_exists('excerpt', $entry)) {
                $entry['excerpt'] = self::cleanText((string) $entry['excerpt']);
            }
            $category = $categories[(int) $entry['id']] ?? null;
            $entry['category_name'] = $category['name'] ?? null;
            $entry['category_slug'] = $category['slug'] ?? null;
            $entry['category_color'] = $category['color'] ?? null;

            $visibility = EntryAccess::normalizeVisibility((string) ($entry['visibility'] ?? EntryAccess::PUBLIC));
            $locked = !self::canViewForFeed($entry, $visibility, $viewer);
            $entry['visibility'] = $visibility;
            $entry['is_locked'] = $locked;
            $entry['visibility_marker'] = in_array(
                $visibility,
                [EntryAccess::PASSWORD, EntryAccess::MEMBERS, EntryAccess::PRIVATE],
                true
            ) ? $visibility : '';
            $entry['visibility_label_key'] = 'post.visibility_' . $visibility;

            if ($locked) {
                // Текст и обложка закрытой записи не должны светиться в ленте.
                // Для платной записи до покупки разрешён только явно заданный анонс.
                $explicitExcerpt = trim((string) ($entry['excerpt'] ?? ''));
                $entry['excerpt'] = '';
                $entry['cover_image'] = null;
                $entry['card_excerpt'] = '';
                $entry['card_excerpt_html'] = '';
                if (EntryAccess::requiresPurchase($entry) && $explicitExcerpt !== '') {
                    $entry['excerpt'] = $explicitExcerpt;
                    $entry['card_excerpt'] = self::filterExcerpt($explicitExcerpt, $entry);
                    $entry['card_excerpt_html'] = InlineHtml::excerpt($explicitExcerpt, 170);
                }
            } else {
                // Один разбор content_json на запись: обложка и оба анонса
                // используют уже декодированные блоки, а не разбирают JSON заново.
                $needsCover = empty($entry['cover_path']) && !EntryAccess::requiresPurchase($entry);
                // excerpt выше уже очищен cleanText(), поэтому пустой анонс — пустая строка.
                $needsPlain = trim((string) ($entry['excerpt'] ?? '')) === '';
                $content = ($needsCover || $needsPlain)
                    ? self::decodeContent(isset($entry['content_json']) ? (string) $entry['content_json'] : null)
                    : null;
                $plainText = $needsPlain ? ($content !== null ? self::plainTextFromData($content) : '') : null;

                $entry['cover_image'] = !empty($entry['cover_path'])
                    ? $entry['cover_path']
                    : (EntryAccess::requiresPurchase($entry) ? null : self::firstContentImageFromData($content));
                // Короткий анонс для карточек не затирает настоящий excerpt,
                // который выводится лидом на странице записи.
                $entry['card_excerpt'] = self::cardExcerpt($entry, $plainText);
                $entry['card_excerpt_html'] = self::cardExcerptHtml($entry, $plainText);
            }
            $entry['tags'] = $tags[(int) $entry['id']] ?? [];
            $entry['comments_count'] = $comments[(int) $entry['id']] ?? 0;
            $entry['reactions_count'] = array_sum($reactions[(int) $entry['id']] ?? []);
        }
        unset($entry);

        return $entries;
    }

    /**
     * Можно ли раскрывать содержимое записи этому зрителю.
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed>|null $viewer
     */
    private static function canViewForFeed(array $entry, string $visibility, ?array $viewer): bool
    {
        if (in_array($visibility, [EntryAccess::PUBLIC, EntryAccess::UNLISTED], true)
            && !EntryAccess::requiresPurchase($entry)
        ) {
            return true;
        }

        try {
            return EntryAccess::canView($entry, $viewer);
        } catch (\Throwable) {
            return false;
        }
    }
}
