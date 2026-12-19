<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Services\Hooks\Hooks;
use App\Bootstrap\BaseContainer;
use App\Services\Hooks\HookManager;
use App\Services\I18n\TranslatorService;

/**
 * Заголовок, описание и robots для страниц-списков: категория, тег, архив, список категорий.
 *
 * Описание берётся из самого термина (`seo_description`, затем `description`), а если оно
 * пустое — собирается из названия и количества записей. Глобальный seo.description_default
 * остаётся запасным вариантом для страниц без своей семантики.
 *
 * Тонкие страницы (пустая категория, тег с числом записей меньше «Минимума записей для
 * индексации тега») отдаются с `noindex, follow`: из индекса выпадают, ссылки продолжают
 * работать и передавать вес.
 */
final class ListingSeo
{
    /** Предел длины meta description: дальше поисковик обрезает сам. */
    public const MAX_DESCRIPTION = 160;

    /** robots для страниц, которым нечего предложить поиску. */
    public const NOINDEX = 'noindex, follow';

    /**
     * @param array<string, mixed> $term
     * @return array{title: string, description: string, robots: string|null}
     */
    public static function category(array $term, int $total, int $page = 1): array
    {
        $name = trim((string) ($term['name'] ?? ''));

        return self::make(
            self::t('seo.category_title', ['name' => $name]),
            (string) ($term['seo_title'] ?? ''),
            (string) ($term['seo_description'] ?? ''),
            (string) ($term['description'] ?? ''),
            self::t('seo.category_description', ['name' => $name, 'count' => $total]),
            $page,
            $total === 0 ? self::NOINDEX : null,
            ['type' => 'category', 'slug' => (string) ($term['slug'] ?? '')]
        );
    }

    /**
     * @param array<string, mixed> $term
     * @return array{title: string, description: string, robots: string|null}
     */
    public static function tag(array $term, int $total, int $page = 1): array
    {
        $name = trim((string) ($term['name'] ?? ''));
        $minimum = \App\Repositories\SettingsLocator::get()->number('seo.tags_min_posts', 0, 50);

        return self::make(
            self::t('seo.tag_title', ['name' => $name]),
            (string) ($term['seo_title'] ?? ''),
            (string) ($term['seo_description'] ?? ''),
            (string) ($term['description'] ?? ''),
            self::t('seo.tag_description', ['name' => $name, 'count' => $total]),
            $page,
            ($minimum > 0 && $total < $minimum) ? self::NOINDEX : null,
            ['type' => 'tag', 'slug' => (string) ($term['slug'] ?? '')]
        );
    }

    /** @return array{title: string, description: string, robots: string|null} */
    public static function archive(int $total, int $page = 1): array
    {
        return self::make(
            self::t('seo.archive_title'),
            '',
            '',
            '',
            self::t('seo.archive_description', ['count' => $total]),
            $page,
            null,
            ['type' => 'archive']
        );
    }

    /** @return array{title: string, description: string, robots: string|null} */
    public static function archiveMonth(int $year, int $month, int $total, int $page = 1): array
    {
        $label = str_pad((string) $month, 2, '0', STR_PAD_LEFT) . '.' . $year;

        return self::make(
            self::t('seo.archive_month_title', ['month' => $label]),
            '',
            '',
            '',
            self::t('seo.archive_month_description', ['month' => $label, 'count' => $total]),
            $page,
            null,
            ['type' => 'archive_month', 'year' => $year, 'month' => $month]
        );
    }

    /** @return array{title: string, description: string, robots: string|null} */
    public static function categories(int $total): array
    {
        return self::make(
            self::t('seo.categories_title'),
            '',
            '',
            '',
            self::t('seo.categories_description', ['count' => $total]),
            1,
            null,
            ['type' => 'categories']
        );
    }

    /**
     * Страница автора: описание собирается из имени и числа записей.
     * Автор без опубликованных записей не индексируется.
     *
     * @param array<string, mixed> $author
     * @return array{title: string, description: string, robots: string|null}
     */
    public static function author(array $author, int $total, int $page = 1): array
    {
        $name = trim((string) ($author['username'] ?? ''));

        return self::make(
            self::t('seo.author_title', ['name' => $name]),
            '',
            '',
            '',
            self::t('seo.author_description', ['name' => $name, 'count' => $total]),
            $page,
            $total === 0 ? self::NOINDEX : null,
            ['type' => 'author', 'slug' => $name]
        );
    }

    /**
     * Собирает пару title/description. Приоритет описания: seo_description термина →
     * обычное описание термина → шаблон с количеством. Заданный seo_title заменяет
     * шаблонный заголовок; номер страницы добавляется к обоим, чтобы страницы
     * пагинации не дублировались.
     *
     * @param array<string, mixed> $context Что за страница: type и её ключ (slug, год, месяц)
     * @return array{title: string, description: string, robots: string|null}
     */
    private static function make(
        string $titleTemplate,
        string $ownTitle,
        string $ownSeoDescription,
        string $ownDescription,
        string $fallback,
        int $page = 1,
        ?string $robots = null,
        array $context = [],
    ): array {
        $title = trim($ownTitle) !== '' ? trim($ownTitle) : $titleTemplate;

        $description = trim($ownSeoDescription);
        if ($description === '') {
            $description = trim($ownDescription);
        }
        if ($description === '') {
            $description = trim($fallback);
        }

        if ($page > 1) {
            $title = self::t('seo.page_title_suffix', ['title' => $title, 'page' => $page]);
            $description .= ' ' . self::t('seo.page_description_suffix', ['page' => $page]);
        }

        return [
            'title' => $title,
            'description' => self::filterDescription(self::shorten($description, self::MAX_DESCRIPTION), $context),
            'robots' => $robots,
        ];
    }

    /** Хуки для тестов; в обычной работе берутся из контейнера при первом обращении. */
    private static ?HookManager $hooks = null;

    /** Подменить менеджер хуков (тесты). */
    public static function useHooks(?HookManager $hooks): void
    {
        self::$hooks = $hooks;
    }

    /**
     * Применить фильтр seo.description к описанию страницы-списка.
     *
     * @param array<string, mixed> $context
     */
    private static function filterDescription(string $description, array $context): string
    {
        $hooks = self::$hooks;
        if ($hooks === null) {
            try {
                $hooks = BaseContainer::instance()->hooks();
            } catch (\Throwable) {
                return $description;
            }
        }

        return (string) $hooks->applyFilters(Hooks::FILTER_SEO_DESCRIPTION, $description, $context);
    }

    /** Обрезка по границе слова с многоточием. */
    public static function shorten(string $text, int $limit): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        $cut = mb_substr($text, 0, $limit);
        $space = mb_strrpos($cut, ' ');

        if ($space !== false && $space > $limit / 2) {
            $cut = mb_substr($cut, 0, $space);
        }

        return rtrim($cut, " \t.,;:—-") . '…';
    }

    /** @param array<string, scalar> $params */
    private static function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->t($key, $params);
    }
}
