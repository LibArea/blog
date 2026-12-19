<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Pagination\PageRows;
use App\Services\Pagination\Paginator;

/**
 * Публичные выборки записей: лента, страницы, поиск, архив, похожие.
 */
final class PostQuery
{
    public const PUBLIC_SELECT = 'SELECT ' . PostSelect::COLUMNS_AUTHOR_COVER
        . ' ' . PostSelect::JOINS_AUTHOR_COVER;

    /** Условие «запись опубликована» с алиасом p. */
    public const PUBLIC_WHERE = "p.`type` = 'post' AND p.`status` = 'published'
               AND p.`visibility` = 'public'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL";

    /** То же без алиаса — для запросов без JOIN. */
    public const PUBLIC_WHERE_PLAIN = "`type` = 'post' AND `status` = 'published'
               AND `visibility` = 'public'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL";

    /**
     * Опубликованная запись типа по slug.
     *
     * Один запрос на любой тип: `posts.type` — данные, а не ветка в контроллере.
     *
     * @return array<string, mixed>|null
     */
    public static function findPublishedByType(string $type, string $slug): ?array
    {
        return self::findPublishedLocalized($type, $slug, false);
    }

    /**
     * SQL-условие языка для публичных списков.
     *
     * Показывает материалы текущего языка, а при fallback — материалы языка
     * по умолчанию, у которых перевода на текущий язык ещё нет.
     *
     * @return array{0:string,1:list<string>}
     */
    public static function localeCondition(string $alias = 'p'): array
    {
        if (!\App\Services\I18n\ContentI18n::enabled()) {
            return ['', []];
        }
        if (count(\App\Services\I18n\ContentI18n::contentLocales()) < 2) {
            return ['', []];
        }

        $current = \App\Services\I18n\ContentLocale::current();
        $default = \App\Services\I18n\ContentI18n::defaultLocale();
        if ($current === $default || !\App\Services\I18n\ContentI18n::fallbackEnabled()) {
            return [' AND ' . $alias . '.`locale` = ?', [$current]];
        }

        return [
            ' AND (' . $alias . '.`locale` = ? OR (' . $alias . '.`locale` = ?'
            . ' AND (' . $alias . '.`translation_group` IS NULL'
            . ' OR NOT EXISTS (SELECT 1 FROM `posts` tr WHERE tr.`translation_group` = ' . $alias . '.`translation_group`'
            . " AND tr.`locale` = ? AND tr.`status` = 'published' AND tr.`deleted_at` IS NULL))))",
            [$current, $default, $current],
        ];
    }

    /**
     * Запись найдена через fallback и относится к другому языку, чем запрошен.
     *
     * @param array<string, mixed> $post
     */
    public static function isFallbackLocale(array $post): bool
    {
        if (!\App\Services\I18n\ContentI18n::enabled()) {
            return false;
        }

        $locale = \App\Services\I18n\Locales::canonical((string) ($post['locale'] ?? ''))
            ?? \App\Services\I18n\ContentI18n::defaultLocale();

        return $locale !== \App\Services\I18n\ContentLocale::current();
    }

    /**
     * Найти опубликованную запись по slug с учётом языка контента.
     *
     * Если переводы включены, сначала ищется версия на текущем языке,
     * затем (при fallback) — на языке по умолчанию. Чужие языки не отдаются.
     *
     * @return array<string, mixed>|null
     */
    private static function findPublishedLocalized(string $type, string $slug, bool $anyVisibility): ?array
    {
        $localized = \App\Services\I18n\ContentI18n::enabled()
            && \App\Services\I18n\ContentI18n::isTranslatableType($type);

        $locales = $localized ? [\App\Services\I18n\ContentLocale::current()] : [null];
        $default = \App\Services\I18n\ContentI18n::defaultLocale();
        if ($localized
            && \App\Services\I18n\ContentI18n::fallbackEnabled()
            && !in_array($default, $locales, true)) {
            $locales[] = $default;
        }

        foreach ($locales as $locale) {
            $sql = self::PUBLIC_SELECT . "
                 WHERE p.`type` = ? AND p.`slug` = ?
                   AND p.`status` = 'published'
                   AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
                   AND p.`deleted_at` IS NULL";
            $params = [$type, $slug];
            if (!$anyVisibility) {
                $sql .= " AND p.`visibility` = 'public'";
            }
            if ($locale !== null) {
                $sql .= ' AND p.`locale` = ?';
                $params[] = $locale;
            }
            $sql .= ' LIMIT 1';

            $row = Db::run($sql, $params)->fetch();
            if ($row !== false) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Опубликованная запись типа по slug независимо от видимости.
     *
     * Нужна маршрутизации: гостю парольная/приватная запись либо показывается
     * после проверки (форма пароля), либо отдаётся 404 — решение принимает
     * контроллер через PostAccess::canView(), а не сама выборка.
     *
     * @return array<string, mixed>|null
     */
    public static function findPublishedAnyVisibility(string $type, string $slug): ?array
    {
        return self::findPublishedLocalized($type, $slug, true);
    }

    /**
     * Опубликованные переводы той же группы (для hreflang и блока переводов).
     *
     * @param array<string, mixed> $post
     * @return array<int, array<string, mixed>>
     */
    public static function translationsForPost(array $post): array
    {
        $group = trim((string) ($post['translation_group'] ?? ''));
        $type = (string) ($post['type'] ?? '');
        $locale = (string) ($post['locale'] ?? '');
        if ($group === '' || $type === '' || !\App\Services\I18n\ContentI18n::isTranslatableType($type)) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::run(
            "SELECT `id`, `locale`, `slug`, `type`, `title`, `status`, `published_at`
             FROM `posts`
             WHERE `translation_group` = ? AND `type` = ?
               AND `status` = 'published' AND `visibility` = 'public'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL
             ORDER BY `locale` ASC, `id` ASC",
            [$group, $type]
        )->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $code = (string) $row['locale'];
            if ($code !== '' && !isset($result[$code])) {
                $result[$code] = $row;
            }
        }
        if ($locale !== '' && !isset($result[$locale])) {
            $result[$locale] = [
                'id' => (int) ($post['id'] ?? 0),
                'locale' => $locale,
                'slug' => (string) ($post['slug'] ?? ''),
                'type' => $type,
                'title' => (string) ($post['title'] ?? ''),
                'status' => (string) ($post['status'] ?? ''),
                'published_at' => $post['published_at'] ?? null,
            ];
        }

        return array_values($result);
    }

    /**
     * Страница записей одного типа.
     *
     * @param array{sql: string, params: array<int, mixed>}|null $condition условие видимости;
     *        null — только публичные записи
     * @return array<int, array<string, mixed>>
     */
    public static function publishedByTypePage(string $type, int $limit, int $offset = 0, ?array $condition = null): array
    {
        [$localeSql, $localeParams] = \App\Services\I18n\ContentI18n::isTranslatableType($type)
            ? self::localeCondition()
            : ['', []];

        if ($condition !== null) {
            $rows = Db::run(
                self::PUBLIC_SELECT . "
                 WHERE p.`type` = ? AND " . $condition['sql'] . $localeSql . "
                 ORDER BY p.`published_at` DESC, p.`id` DESC
                 LIMIT ? OFFSET ?",
                [$type, ...$condition['params'], ...$localeParams, $limit, $offset]
            )->fetchAll();

            return (array) $rows;
        }

        $rows = Db::run(
            self::PUBLIC_SELECT . "
             WHERE p.`type` = ?
               AND p.`status` = 'published'
               AND p.`visibility` = 'public'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL" . $localeSql . "
             ORDER BY p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [$type, ...$localeParams, $limit, $offset]
        )->fetchAll();

        return (array) $rows;
    }

    /** Сколько опубликованных записей типа.
     *
     * @param array{sql: string, params: array<int, mixed>}|null $condition условие видимости
     */
    public static function countPublishedByType(string $type, ?array $condition = null): int
    {
        [$localeSql, $localeParams] = \App\Services\I18n\ContentI18n::isTranslatableType($type)
            ? self::localeCondition()
            : ['', []];

        if ($condition !== null) {
            return (int) Db::run(
                "SELECT COUNT(*) FROM `posts` p WHERE p.`type` = ? AND " . $condition['sql'] . $localeSql,
                [$type, ...$condition['params'], ...$localeParams]
            )->fetchColumn();
        }

        return (int) Db::run(
            "SELECT COUNT(*) FROM `posts` p
             WHERE p.`type` = ? AND p.`status` = 'published'
               AND p.`visibility` = 'public'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL" . $localeSql,
            [$type, ...$localeParams]
        )->fetchColumn();
    }
    public static function countPublished(): int
    {
        return (int) Db::run(
            "SELECT COUNT(*) FROM `posts`
             WHERE " . self::PUBLIC_WHERE_PLAIN
        )->fetchColumn();
    }

    /**
     * Общее число записей по условию — для пустой страницы за пределами выдачи.
     *
     * `COUNT(*) OVER ()` живёт в строках результата, поэтому на странице без
     * строк total взять неоткуда: без досчёта пагинация показывала «1 страница».
     *
     * @param array<int, int|string> $params
     */
    public static function countPage(string $where, array $params = []): int
    {
        return (int) Db::run(
            "SELECT COUNT(*) FROM `posts` p WHERE " . $where,
            $params
        )->fetchColumn();
    }

    /**
     * Число записей, видимых зрителю по условию ленты.
     *
     * @param array{sql: string, params: array<int, mixed>} $condition
     */
    public static function countVisible(array $condition): int
    {
        [$localeSql, $localeParams] = self::localeCondition();

        return (int) Db::run(
            "SELECT COUNT(*) FROM `posts` p WHERE p.`type` = 'post' AND " . $condition['sql'] . $localeSql,
            [...$condition['params'], ...$localeParams]
        )->fetchColumn();
    }

    /**
     * Лента опубликованных записей вместе с общим числом — одним запросом.
     *
     * Список и total берутся из одного результата (`COUNT(*) OVER ()`),
     * поэтому не могут разойтись. Возвращает [строки, общее число].
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public static function latestPublishedPage(int $limit, int $offset = 0): array
    {
        [$localeSql, $localeParams] = self::localeCondition();
        $rows = Db::run(
            'SELECT ' . PostSelect::COLUMNS_AUTHOR_COVER . ",
                    COUNT(*) OVER () AS `total` "
             . PostSelect::JOINS_AUTHOR_COVER . "
             WHERE " . self::PUBLIC_WHERE . $localeSql . "
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [...$localeParams, $limit, $offset]
        )->fetchAll();

        [$posts, $total] = PageRows::split((array) $rows);

        if ($posts === [] && $offset > 0) {
            $total = self::countPage(self::PUBLIC_WHERE . $localeSql, $localeParams);
        }

        return [$posts, $total];
    }

    /**
     * Лента записей с учётом видимости для зрителя вместе с общим числом.
     *
     * Условие строит FeedVisibility::condition() (его можно расширить хуком
     * feed.visibility), а метод отвечает за поля, сортировку и пагинацию.
     *
     * @param array{sql: string, params: array<int, mixed>} $condition
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public static function visibleFeedPage(array $condition, int $limit, int $offset = 0): array
    {
        $where = "p.`type` = 'post' AND " . $condition['sql'];
        [$localeSql, $localeParams] = self::localeCondition();
        $where .= $localeSql;

        $rows = Db::run(
            'SELECT ' . PostSelect::COLUMNS_AUTHOR_COVER . ",
                    COUNT(*) OVER () AS `total` "
             . PostSelect::JOINS_AUTHOR_COVER . "
             WHERE " . $where . "
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [...$condition['params'], ...$localeParams, $limit, $offset]
        )->fetchAll();

        [$posts, $total] = PageRows::split((array) $rows);

        if ($posts === [] && $offset > 0) {
            $total = self::countPage($where, [...$condition['params'], ...$localeParams]);
        }

        return [$posts, $total];
    }

    /**
     * Публикации автора вместе с общим числом — одним запросом.
     *
     * @param array{sql: string, params: array<int, mixed>}|null $condition условие видимости;
     *        null — только публичные записи
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public static function latestByAuthorPage(int $authorId, int $limit, int $offset = 0, ?array $condition = null): array
    {
        $where = $condition !== null
            ? "p.`type` = 'post' AND " . $condition['sql']
            : self::PUBLIC_WHERE;
        $conditionParams = $condition !== null ? $condition['params'] : [];
        [$localeSql, $localeParams] = self::localeCondition();
        $where .= $localeSql;
        $conditionParams = [...$conditionParams, ...$localeParams];

        $rows = Db::run(
            'SELECT ' . PostSelect::COLUMNS_AUTHOR_COVER . ",
                    COUNT(*) OVER () AS `total` "
             . PostSelect::JOINS_AUTHOR_COVER . "
             WHERE " . $where . " AND (p.`author_id` = ? OR EXISTS (SELECT 1 FROM `post_authors` pa WHERE pa.`post_id` = p.`id` AND pa.`user_id` = ?))
             ORDER BY p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [...$conditionParams, $authorId, $authorId, $limit, $offset]
        )->fetchAll();

        [$posts, $total] = PageRows::split((array) $rows);

        if ($posts === [] && $offset > 0) {
            $total = self::countPage(
                $where . " AND (p.`author_id` = ? OR EXISTS (SELECT 1 FROM `post_authors` pa WHERE pa.`post_id` = p.`id` AND pa.`user_id` = ?))",
                [...$conditionParams, $authorId, $authorId]
            );
        }

        return [$posts, $total];
    }

    /**
     * Опубликованные посты, последние сверху.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function latestPublished(int $limit, int $offset = 0): array
    {
        [$localeSql, $localeParams] = self::localeCondition();
        $rows = Db::run(
            self::PUBLIC_SELECT . "
             WHERE " . self::PUBLIC_WHERE . $localeSql . "
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [...$localeParams, $limit, $offset]
        )->fetchAll();

        return (array) $rows;
    }

    /** @return array<string, mixed>|null */
    public static function findBySlug(string $slug): ?array
    {
        return self::findPublishedLocalized('post', $slug, false);
    }

    /** Опубликованная запись по id (для реакций и подобных действий).
     * @return array<string, mixed>|null */
    public static function findPublishedById(int $id): ?array
    {
        $row = Db::run(
            self::PUBLIC_SELECT . "
             WHERE p.`id` = ? AND " . self::PUBLIC_WHERE . "
             LIMIT 1",
            [$id]
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Опубликованная запись типа post по id независимо от видимости.
     *
     * Нужна оплате: купить можно публичную запись, запись по прямой ссылке
     * или запись для зарегистрированных, но не приватную.
     *
     * @return array<string, mixed>|null
     */
    public static function findPublishedByIdAnyVisibility(int $id): ?array
    {
        $row = Db::run(
            self::PUBLIC_SELECT . "
             WHERE p.`id` = ? AND p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL
             LIMIT 1",
            [$id]
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Опубликованные записи по списку id, в порядке публикации.
     *
     * Для подборок и серий: id приходят из своей таблицы (метаданные, связи),
     * а фильтр «опубликовано» должен остаться в одном месте.
     *
     * @param array<int, int> $ids
     * @return array<int, array<string, mixed>>
     */
    public static function publishedByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0
        )));

        if ($ids === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));

        $rows = Db::run(
            self::PUBLIC_SELECT . "
             WHERE p.`id` IN (" . $placeholders . ") AND " . self::PUBLIC_WHERE . "
             ORDER BY p.`published_at` ASC, p.`id` ASC",
            $ids
        )->fetchAll();

        return (array) $rows;
    }

    /**
     * Опубликованные страницы для выбора юридического документа.
     *
     * @return array<int, array{id:int, title:string, slug:string}>
     */
    public static function publishedPages(): array
    {
        $rows = Db::run(
            "SELECT `id`, `title`, `slug` FROM `posts`
             WHERE `type` = 'page' AND `status` = 'published'
               AND `visibility` = 'public'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL
             ORDER BY `title` ASC, `id` ASC"
        )->fetchAll();

        $pages = [];
        foreach ((array) $rows as $row) {
            $pages[] = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'slug' => (string) $row['slug'],
            ];
        }

        return $pages;
    }

    /** @return array{id:int, title:string, slug:string}|null */
    public static function publishedPage(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }

        $row = Db::run(
            "SELECT `id`, `title`, `slug` FROM `posts`
             WHERE `id` = ? AND `type` = 'page' AND `status` = 'published'
               AND `visibility` = 'public'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL
             LIMIT 1",
            [$id]
        )->fetch();

        if ($row === false) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'slug' => (string) $row['slug'],
        ];
    }

    /** @return array<string, mixed>|null */
    public static function firstPage(): ?array
    {
        $row = Db::run(
            "SELECT `id`, `title`, `slug` FROM `posts`
             WHERE `type` = 'page' AND `status` = 'published'
               AND `visibility` = 'public'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL
             ORDER BY `created_at` ASC, `id` ASC
             LIMIT 1"
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Поиск записей вместе с общим числом совпадений — одним запросом.
     *
     * @param array{sql: string, params: array<int, mixed>}|null $condition условие видимости;
     *        null — только публичные записи
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public static function searchPage(string $query, int $limit, int $offset = 0, ?array $condition = null): array
    {
        return PostSearch::page($query, $limit, $offset, $condition);
    }

    /** Список годов и месяцев публикаций для архива.
     * @param array{sql: string, params: array<int, mixed>}|null $condition условие видимости
     * @return array<int, array<string, mixed>> */
    public static function archiveMonths(?array $condition = null): array
    {
        return PostArchive::months($condition);
    }

    /** Посты за конкретный месяц.
     * @param array{sql: string, params: array<int, mixed>}|null $condition условие видимости
     * @return array<int, array<string, mixed>> */
    public static function byYearMonth(int $year, int $month, ?array $condition = null): array
    {
        return PostArchive::byYearMonth($year, $month, $condition);
    }

    /**
     * Похожие записи: совпадение по категории весит больше, чем по тегу
     * (общая категория — 2 балла, общий тег — 1). Если совпадений не хватает
     * до лимита, список добирается свежими публикациями, которых в нём ещё нет.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function related(int $postId, int $limit = 3): array
    {
        $limit = Paginator::clampLimit($limit, 3, 10);
        [$localeSql, $localeParams] = self::localeCondition();

        $related = Db::run(
            "SELECT p.`id`, p.`slug`, p.`title`, p.`excerpt`, p.`content_json`, p.`price`, p.`published_at`, p.`reading_minutes`,
                    m.`path` AS `cover_path`,
                    SUM(IF(t.`taxonomy` = 'category', 2, 1)) AS `shared`
             FROM `term_relationships` tr1
             JOIN `taxonomies` t ON t.`id` = tr1.`taxonomy_id`
             JOIN `term_relationships` tr2
               ON tr2.`taxonomy_id` = tr1.`taxonomy_id` AND tr2.`post_id` <> tr1.`post_id`
             JOIN `posts` p ON p.`id` = tr2.`post_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE tr1.`post_id` = ?
               AND " . self::PUBLIC_WHERE . $localeSql . "
             GROUP BY p.`id`, p.`slug`, p.`title`, p.`excerpt`, p.`content_json`, p.`price`, p.`published_at`, p.`reading_minutes`, m.`path`
             ORDER BY `shared` DESC, p.`published_at` DESC, p.`id` DESC
             LIMIT ?",
            [$postId, ...$localeParams, $limit]
        )->fetchAll();
        if (count($related) >= $limit) {
            return $related;
        }

        // Добираем свежими публикациями: лучше три ссылки, чем одна.
        $exclude = array_map(static fn (array $row): int => (int) $row['id'], $related);
        $exclude[] = $postId;
        $placeholders = implode(',', array_fill(0, count($exclude), '?'));

        $extra = Db::run(
            "SELECT p.`id`, p.`slug`, p.`title`, p.`excerpt`, p.`content_json`, p.`price`, p.`published_at`, p.`reading_minutes`,
                    m.`path` AS `cover_path`
             FROM `posts` p
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE " . self::PUBLIC_WHERE . $localeSql . " AND p.`id` NOT IN ($placeholders)
             ORDER BY p.`published_at` DESC, p.`id` DESC
             LIMIT ?",
            array_merge($localeParams, $exclude, [$limit - count($related)])
        )->fetchAll();

        return array_merge($related, $extra);
    }

    /**
     * Опубликованная запись по id независимо от видимости.
     * Право просмотра проверяет вызывающий код через PostAccess::canView().
     *
     * @return array<string, mixed>|null
     */
    public static function findPublishedAnyVisibilityById(int $id, string $type = 'post'): ?array
    {
        $row = Db::run(
            self::PUBLIC_SELECT . "
             WHERE p.`id` = ? AND p.`type` = ?
               AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL
             LIMIT 1",
            [$id, $type]
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Время последнего изменения среди опубликованных записей — для lastmod главной.
     */
    public static function lastPublishedUpdate(): ?string
    {
        return PostArchive::lastUpdate();
    }

    /** Записи для карты сайта: только типы, у которых включён sitemap.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function sitemapEntries(): array
    {
        return PostArchive::sitemapEntries();
    }

    /** Увеличить счётчик просмотров записи без сдвига даты последней правки. */
    public static function incrementViews(int $postId): void
    {
        Db::run(
            'UPDATE `posts` SET `views` = `views` + 1, `updated_at` = `updated_at` WHERE `id` = ?',
            [$postId]
        );
    }

    /**
     * Опубликованные записи с полями для аудита контента, новые сверху.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function publishedForAudit(): array
    {
        $rows = Db::run(
            "SELECT p.`id`, p.`title`, p.`slug`, p.`excerpt`, p.`cover_id`, p.`content_json`
             FROM `posts` p
             WHERE p.`type` = 'post' AND p.`status` = 'published'
               AND p.`deleted_at` IS NULL
             ORDER BY p.`id` DESC"
        )->fetchAll();

        return (array) $rows;
    }

    /** Все slug опубликованных записей (для проверки внутренних ссылок).
     *
     * @return array<string, true>
     */
    public static function publishedSlugs(): array
    {
        $slugs = [];
        foreach (Db::run(
            "SELECT `slug` FROM `posts` WHERE `type` = 'post' AND `status` = 'published'
               AND `deleted_at` IS NULL"
        )->fetchAll() as $row) {
            $slugs[(string) $row['slug']] = true;
        }

        return $slugs;
    }

    /** Сумма просмотров всех не удалённых записей (вариант — только автора). */
    public static function totalViews(?int $authorId = null): int
    {
        $sql = 'SELECT COALESCE(SUM(`views`), 0) FROM `posts` WHERE `deleted_at` IS NULL';
        $params = [];
        if ($authorId !== null) {
            $sql .= ' AND `author_id` = ?';
            $params[] = $authorId;
        }

        return (int) Db::run($sql, $params)->fetchColumn();
    }

    /**
     * Сводка по вопросам читателей.
     *
     * @return array{total:int,pending:int,published:int}
     */
    public static function questionCounts(?int $authorId = null): array
    {
        $sql = "SELECT
                COALESCE(SUM(`deleted_at` IS NULL), 0) AS `total`,
                COALESCE(SUM(`deleted_at` IS NULL AND `status` = 'pending'), 0) AS `pending`,
                COALESCE(SUM(`deleted_at` IS NULL AND `status` = 'published'), 0) AS `published`
             FROM `posts` WHERE `type` = 'question'";
        $params = [];
        if ($authorId !== null) {
            $sql .= ' AND `author_id` = ?';
            $params[] = $authorId;
        }

        $row = Db::run($sql, $params)->fetch();

        return [
            'total' => (int) ($row['total'] ?? 0),
            'pending' => (int) ($row['pending'] ?? 0),
            'published' => (int) ($row['published'] ?? 0),
        ];
    }

    /**
     * Опубликованные записи по дням для графика активности.
     *
     * @return array<string, int> дата (Y-m-d) => число записей
     */
    public static function publishedByDay(string $from, ?int $authorId = null): array
    {
        $sql = 'SELECT DATE(`published_at`) AS `d`, COUNT(*) AS `c`
             FROM `posts`
             WHERE `status` = \'published\' AND `deleted_at` IS NULL AND `published_at` >= ?';
        $params = [$from . ' 00:00:00'];
        if ($authorId !== null) {
            $sql .= ' AND `author_id` = ?';
            $params[] = $authorId;
        }
        $sql .= ' GROUP BY DATE(`published_at`)';

        return self::daysMap(Db::run($sql, $params)->fetchAll());
    }

    /**
     * Последние записи (все типы) для дашборда.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function recentForAdmin(int $limit, ?int $authorId = null): array
    {
        $sql = 'SELECT `id`, `title`, `slug`, `status`, `published_at`, `created_at`, `type`
             FROM `posts`
             WHERE `deleted_at` IS NULL';
        $params = [];
        if ($authorId !== null) {
            $sql .= ' AND `author_id` = ?';
            $params[] = $authorId;
        }
        $sql .= ' ORDER BY `id` DESC LIMIT ?';
        $params[] = $limit;

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::run($sql, $params)->fetchAll();

        return $rows;
    }

    /**
     * Строки вида дата=>счётчик из запроса DATE()/COUNT.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, int>
     */
    private static function daysMap(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['d']] = (int) $row['c'];
        }

        return $result;
    }
}
