<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;
use App\Services\Pagination\PageRows;
use App\Services\Pagination\Paginator;

/**
 * Публичные выборки записей: лента, страницы, поиск, архив, похожие.
 */
final class EntryQuery
{
    public const PUBLIC_SELECT = 'SELECT ' . EntrySelect::COLUMNS_AUTHOR_COVER
        . ' ' . EntrySelect::JOINS_AUTHOR_COVER;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Опубликованная запись типа по slug.
     *
     * Один запрос на любой тип: `posts.type` — данные, а не ветка в контроллере.
     *
     * @return array<string, mixed>|null
     */
    public function findPublishedByType(string $type, string $slug): ?array
    {
        return $this->findPublishedLocalized($type, $slug, false);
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
        $default = \App\Services\I18n\ContentI18n::defaultLocale();
        if (!\App\Services\I18n\ContentI18n::enabled()) {
            return [' AND ' . $alias . '.`locale` = ?', [$default]];
        }

        $current = \App\Services\I18n\ContentLocale::current();
        // При одном активном языке переводы других языков скрыты: отключённый
        // язык остаётся в базе до повторного включения.
        if (count(\App\Services\I18n\ContentI18n::contentLocales()) < 2
            || $current === $default
            || !\App\Services\I18n\ContentI18n::fallbackEnabled()
        ) {
            return [' AND ' . $alias . '.`locale` = ?', [$current]];
        }

        return [
            ' AND (' . $alias . '.`locale` = ? OR (' . $alias . '.`locale` = ?'
            . ' AND (' . $alias . '.`translation_group` IS NULL'
            . ' OR NOT EXISTS (SELECT 1 FROM `entries` tr WHERE tr.`translation_group` = ' . $alias . '.`translation_group`'
            . " AND tr.`locale` = ? AND tr.`status` = 'published' AND tr.`deleted_at` IS NULL"
            . ' AND tr.`published_at` IS NOT NULL AND tr.`published_at` <= NOW()))))',
            [$current, $default, $current],
        ];
    }

    /**
     * Запись найдена через fallback и относится к другому языку, чем запрошен.
     *
     * @param array<string, mixed> $entry
     */
    public static function isFallbackLocale(array $entry): bool
    {
        if (!\App\Services\I18n\ContentI18n::enabled()) {
            return false;
        }

        return \App\Services\I18n\ContentLocale::isFallbackLocale(isset($entry['locale']) ? (string) $entry['locale'] : null);
    }

    /**
     * Найти опубликованную запись по slug с учётом языка контента.
     *
     * Если переводы включены, сначала ищется версия на текущем языке,
     * затем (при fallback) — на языке по умолчанию. Чужие языки не отдаются.
     *
     * @return array<string, mixed>|null
     */
    private function findPublishedLocalized(string $type, string $slug, bool $anyVisibility): ?array
    {
        $translatable = \App\Services\I18n\ContentI18n::isTranslatableType($type);
        $default = \App\Services\I18n\ContentI18n::defaultLocale();

        if (!\App\Services\I18n\ContentI18n::enabled()) {
            $locales = $translatable ? [$default] : [null];
        } else {
            $localized = $translatable;
            $locales = $localized ? [\App\Services\I18n\ContentLocale::current()] : [null];
            if ($localized
                && \App\Services\I18n\ContentI18n::fallbackEnabled()
                && !in_array($default, $locales, true)) {
                $locales[] = $default;
            }
        }

        foreach ($locales as $locale) {
            $sql = self::PUBLIC_SELECT . "
                 WHERE p.`type` = ? AND p.`slug` = ?
                   AND " . PublishedScope::where('p', null, !$anyVisibility);
            $params = [$type, $slug];
            if ($locale !== null) {
                $sql .= ' AND p.`locale` = ?';
                $params[] = $locale;
            }
            $sql .= ' LIMIT 1';

            $row = $this->db->run($sql, $params)->fetch();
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
     * контроллер через EntryAccess::canView(), а не сама выборка.
     *
     * @return array<string, mixed>|null
     */
    public function findPublishedAnyVisibility(string $type, string $slug): ?array
    {
        return $this->findPublishedLocalized($type, $slug, true);
    }

    /**
     * Опубликованная запись по slug среди нескольких типов за один запрос.
     *
     * Типы перечисляются в порядке приоритета: если slug нашёлся у нескольких
     * типов, побеждает тот, что стоит раньше (как при переборе в контроллере).
     * Внутри типа сначала берётся версия на текущем языке, затем (при
     * fallback) — на языке по умолчанию; нетранслируемые типы ищутся без
     * ограничения по языку. Видимость не проверяется — как и у
     * findPublishedAnyVisibility(), решение о показе принимает EntryAccess.
     *
     * @param list<string> $types
     * @return array<string, mixed>|null
     */
    public function findPublishedAnyVisibilityAmong(array $types, string $slug): ?array
    {
        if ($types === []) {
            return null;
        }

        $i18n = \App\Services\I18n\ContentI18n::class;
        $i18nEnabled = $i18n::enabled();
        $default = $i18n::defaultLocale();
        $current = \App\Services\I18n\ContentLocale::current();

        $conditions = [];
        $whereParams = [];
        foreach ($types as $type) {
            if (!$i18n::isTranslatableType($type)) {
                $conditions[] = 'p.`type` = ?';
                $whereParams[] = $type;
                continue;
            }

            if (!$i18nEnabled) {
                $locales = [$default];
            } else {
                $locales = [$current];
                if ($i18n::fallbackEnabled() && !in_array($default, $locales, true)) {
                    $locales[] = $default;
                }
            }

            $placeholders = implode(', ', array_fill(0, count($locales), '?'));
            $conditions[] = "(p.`type` = ? AND p.`locale` IN ({$placeholders}))";
            $whereParams[] = $type;
            foreach ($locales as $locale) {
                $whereParams[] = $locale;
            }
        }

        $typeOrder = 'CASE p.`type`';
        $orderParams = [];
        foreach (array_values($types) as $rank => $type) {
            $typeOrder .= ' WHEN ? THEN ' . $rank;
            $orderParams[] = $type;
        }
        $typeOrder .= ' ELSE ' . count($types) . ' END';

        $sql = self::PUBLIC_SELECT . "
             WHERE p.`slug` = ?
               AND (" . implode(' OR ', $conditions) . ")
               AND " . PublishedScope::where('p', null, false) . "
             ORDER BY " . $typeOrder . ", CASE WHEN p.`locale` = ? THEN 0 ELSE 1 END, p.`id` ASC
             LIMIT 1";

        $row = $this->db->run($sql, [...[$slug], ...$whereParams, ...$orderParams, $current])->fetch();

        return $row !== false ? $row : null;
    }

    /**
     * Опубликованные переводы той же группы (для hreflang и блока переводов).
     *
     * @param array<string, mixed> $entry
     * @return array<int, array<string, mixed>>
     */
    public function translationsForPost(array $entry): array
    {
        $group = trim((string) ($entry['translation_group'] ?? ''));
        $type = (string) ($entry['type'] ?? '');
        $locale = (string) ($entry['locale'] ?? '');
        if ($group === '' || $type === '' || !\App\Services\I18n\ContentI18n::isTranslatableType($type)) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run(
            "SELECT `id`, `locale`, `slug`, `type`, `title`, `status`, `published_at`
             FROM `entries`
             WHERE `translation_group` = ? AND `type` = ?
               AND " . PublishedScope::where('', null) . "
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
                'id' => (int) ($entry['id'] ?? 0),
                'locale' => $locale,
                'slug' => (string) ($entry['slug'] ?? ''),
                'type' => $type,
                'title' => (string) ($entry['title'] ?? ''),
                'status' => (string) ($entry['status'] ?? ''),
                'published_at' => $entry['published_at'] ?? null,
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
    public function publishedByTypePage(string $type, int $limit, int $offset = 0, ?array $condition = null): array
    {
        [$localeSql, $localeParams] = \App\Services\I18n\ContentI18n::isTranslatableType($type)
            ? self::localeCondition()
            : ['', []];

        if ($condition !== null) {
            $rows = $this->db->run(
                self::PUBLIC_SELECT . "
                 WHERE p.`type` = ? AND " . $condition['sql'] . $localeSql . "
                 ORDER BY p.`published_at` DESC, p.`id` DESC
                 LIMIT ? OFFSET ?",
                [$type, ...$condition['params'], ...$localeParams, $limit, $offset]
            )->fetchAll();

            return (array) $rows;
        }

        $rows = $this->db->run(
            self::PUBLIC_SELECT . "
             WHERE p.`type` = ?
               AND " . PublishedScope::where('p', null) . $localeSql . "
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
    public function countPublishedByType(string $type, ?array $condition = null): int
    {
        [$localeSql, $localeParams] = \App\Services\I18n\ContentI18n::isTranslatableType($type)
            ? self::localeCondition()
            : ['', []];

        if ($condition !== null) {
            return (int) $this->db->run(
                "SELECT COUNT(*) FROM `entries` p WHERE p.`type` = ? AND " . $condition['sql'] . $localeSql,
                [$type, ...$condition['params'], ...$localeParams]
            )->fetchColumn();
        }

        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `entries` p
             WHERE p.`type` = ? AND " . PublishedScope::where('p', null) . $localeSql,
            [$type, ...$localeParams]
        )->fetchColumn();
    }
    public function countPublished(): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `entries`
             WHERE " . PublishedScope::where('')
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
    public function countPage(string $where, array $params = []): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `entries` p WHERE " . $where,
            $params
        )->fetchColumn();
    }

    /**
     * Число записей, видимых зрителю по условию ленты.
     *
     * @param array{sql: string, params: array<int, mixed>} $condition
     */
    public function countVisible(array $condition): int
    {
        [$typeSql, $typeParams] = \App\Services\Content\EntryTypes::feedSql();
        [$localeSql, $localeParams] = self::localeCondition();

        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `entries` p WHERE " . $typeSql . ' AND ' . $condition['sql'] . $localeSql,
            [...$typeParams, ...$condition['params'], ...$localeParams]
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
    public function latestPublishedPage(int $limit, int $offset = 0): array
    {
        [$typeSql, $typeParams] = \App\Services\Content\EntryTypes::feedSql();
        [$localeSql, $localeParams] = self::localeCondition();
        $where = $typeSql . ' AND ' . PublishedScope::where('p', null) . $localeSql;
        $params = [...$typeParams, ...$localeParams];

        $rows = $this->db->run(
            'SELECT ' . EntrySelect::COLUMNS_AUTHOR_COVER . ",
                    COUNT(*) OVER () AS `total` "
             . EntrySelect::JOINS_AUTHOR_COVER . "
             WHERE " . $where . "
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [...$params, $limit, $offset]
        )->fetchAll();

        [$entries, $total] = PageRows::split((array) $rows);

        if ($entries === [] && $offset > 0) {
            $total = $this->countPage($where, $params);
        }

        return [$entries, $total];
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
    public function visibleFeedPage(array $condition, int $limit, int $offset = 0): array
    {
        [$typeSql, $typeParams] = \App\Services\Content\EntryTypes::feedSql();
        $where = $typeSql . ' AND ' . $condition['sql'];
        [$localeSql, $localeParams] = self::localeCondition();
        $where .= $localeSql;
        $params = [...$typeParams, ...$condition['params'], ...$localeParams];

        $rows = $this->db->run(
            'SELECT ' . EntrySelect::COLUMNS_AUTHOR_COVER . ",
                    COUNT(*) OVER () AS `total` "
             . EntrySelect::JOINS_AUTHOR_COVER . "
             WHERE " . $where . "
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [...$params, $limit, $offset]
        )->fetchAll();

        [$entries, $total] = PageRows::split((array) $rows);

        if ($entries === [] && $offset > 0) {
            $total = $this->countPage($where, $params);
        }

        return [$entries, $total];
    }

    /**
     * Публикации автора вместе с общим числом — одним запросом.
     *
     * @param array{sql: string, params: array<int, mixed>}|null $condition условие видимости;
     *        null — только публичные записи
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public function latestByAuthorPage(int $authorId, int $limit, int $offset = 0, ?array $condition = null): array
    {
        [$typeSql, $typeParams] = \App\Services\Content\EntryTypes::feedSql();
        $where = $typeSql . ' AND ' . ($condition !== null ? $condition['sql'] : PublishedScope::where('p', null));
        $conditionParams = [...$typeParams, ...($condition !== null ? $condition['params'] : [])];
        [$localeSql, $localeParams] = self::localeCondition();
        $where .= $localeSql;
        $conditionParams = [...$conditionParams, ...$localeParams];

        $rows = $this->db->run(
            'SELECT ' . EntrySelect::COLUMNS_AUTHOR_COVER . ",
                    COUNT(*) OVER () AS `total` "
             . EntrySelect::JOINS_AUTHOR_COVER . "
             WHERE " . $where . " AND (p.`author_id` = ? OR EXISTS (SELECT 1 FROM `entry_authors` pa WHERE pa.`entry_id` = p.`id` AND pa.`user_id` = ?))
             ORDER BY p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [...$conditionParams, $authorId, $authorId, $limit, $offset]
        )->fetchAll();

        [$entries, $total] = PageRows::split((array) $rows);

        if ($entries === [] && $offset > 0) {
            $total = $this->countPage(
                $where . " AND (p.`author_id` = ? OR EXISTS (SELECT 1 FROM `entry_authors` pa WHERE pa.`entry_id` = p.`id` AND pa.`user_id` = ?))",
                [...$conditionParams, $authorId, $authorId]
            );
        }

        return [$entries, $total];
    }

    /**
     * Опубликованные посты, последние сверху.
     *
     * @return array<int, array<string, mixed>>
     */
    public function latestPublished(int $limit, int $offset = 0): array
    {
        [$localeSql, $localeParams] = self::localeCondition();
        [$typeSql, $typeParams] = \App\Services\Content\EntryTypes::feedSql();
        $rows = $this->db->run(
            self::PUBLIC_SELECT . "
             WHERE " . $typeSql . ' AND ' . PublishedScope::where('p', null) . $localeSql . "
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [...$typeParams, ...$localeParams, $limit, $offset]
        )->fetchAll();

        return (array) $rows;
    }

    /** @return array<string, mixed>|null */
    public function findBySlug(string $slug): ?array
    {
        return $this->findPublishedLocalized('post', $slug, false);
    }

    /**
     * Публичная опубликованная запись для карточки внутренней ссылки в редакторе.
     *
     * Ищет среди публичных типов с собственным адресом (в порядке приоритета);
     * язык можно передать из разобранного адреса, иначе поиск идёт без его
     * ограничения.
     *
     * @return array<string, mixed>|null
     */
    public function findPublishedPostForLink(string $slug, ?string $locale = null, ?string $type = null): ?array
    {
        $slug = trim($slug);
        if ($slug === '' || strlen($slug) > 191) {
            return null;
        }

        $types = $type !== null && $type !== ''
            ? [$type]
            : array_values(array_map('strval', array_keys(\App\Services\Content\EntryTypes::routable())));
        if ($types === []) {
            return null;
        }

        [$typeSql, $typeParams] = \App\Services\Content\EntryTypes::sqlIn($types);
        $sql = self::PUBLIC_SELECT . "
             WHERE " . $typeSql . " AND p.`slug` = ?
               AND " . PublishedScope::where('p', null);
        $params = [...$typeParams, $slug];

        if (\App\Services\I18n\Locales::isProvided($locale)) {
            $sql .= ' AND p.`locale` = ?';
            $params[] = $locale;
        }

        $order = 'CASE p.`type`';
        $orderParams = [];
        foreach ($types as $rank => $item) {
            $order .= ' WHEN ? THEN ' . $rank;
            $orderParams[] = $item;
        }
        $order .= ' ELSE ' . count($types) . ' END';

        $sql .= ' ORDER BY ' . $order . ', p.`published_at` DESC, p.`id` DESC LIMIT 1';
        $row = $this->db->run($sql, [...$params, ...$orderParams])->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Опубликованная запись по id (для реакций и подобных действий).
     *
     * @param string|null $type тип записи; null — запись любого типа
     * @return array<string, mixed>|null
     */
    public function findPublishedById(int $id, ?string $type = 'post'): ?array
    {
        $row = $this->db->run(
            self::PUBLIC_SELECT . "
             WHERE p.`id` = ? AND " . PublishedScope::where('p', $type) . "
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
    public function findPublishedByIdAnyVisibility(int $id): ?array
    {
        $row = $this->db->run(
            self::PUBLIC_SELECT . "
             WHERE p.`id` = ? AND " . PublishedScope::where('p', 'post', false) . "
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
    public function publishedByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0
        )));

        if ($ids === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));

        $rows = $this->db->run(
            self::PUBLIC_SELECT . "
             WHERE p.`id` IN (" . $placeholders . ") AND " . PublishedScope::where() . "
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
    public function publishedPages(): array
    {
        $rows = $this->db->run(
            "SELECT `id`, `title`, `slug` FROM `entries`
             WHERE " . PublishedScope::where('', 'page') . "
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

    /** @return array{id:int, title:string, slug:string, locale:string}|null */
    public function publishedPage(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }

        $row = $this->db->run(
            "SELECT `id`, `title`, `slug`, `locale` FROM `entries`
             WHERE `id` = ? AND " . PublishedScope::where('', 'page') . "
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
            'locale' => (string) ($row['locale'] ?? ''),
        ];
    }

    /** @return array<string, mixed>|null */
    public function firstPage(): ?array
    {
        $row = $this->db->run(
            "SELECT `id`, `title`, `slug` FROM `entries`
             WHERE " . PublishedScope::where('', 'page') . "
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
    public function searchPage(string $query, int $limit, int $offset = 0, ?array $condition = null): array
    {
        return (new EntrySearch($this->db))->page($query, $limit, $offset, $condition);
    }

    /** Список годов и месяцев публикаций для архива.
     * @param array{sql: string, params: array<int, mixed>}|null $condition условие видимости
     * @return array<int, array<string, mixed>> */
    public function archiveMonths(?array $condition = null): array
    {
        return (new EntryArchive($this->db))->months($condition);
    }

    /** Посты за конкретный месяц.
     * @param array{sql: string, params: array<int, mixed>}|null $condition условие видимости
     * @return array<int, array<string, mixed>> */
    public function byYearMonth(int $year, int $month, ?array $condition = null): array
    {
        return (new EntryArchive($this->db))->byYearMonth($year, $month, $condition);
    }

    /**
     * Похожие записи: совпадение по категории весит больше, чем по тегу
     * (общая категория — 2 балла, общий тег — 1). Если совпадений не хватает
     * до лимита, список добирается свежими публикациями, которых в нём ещё нет.
     *
     * @return array<int, array<string, mixed>>
     */
    public function related(int $postId, int $limit = 3): array
    {
        $limit = Paginator::clampLimit($limit, 3, 10);
        [$typeSql, $typeParams] = \App\Services\Content\EntryTypes::feedSql();
        [$localeSql, $localeParams] = self::localeCondition();

        $related = $this->db->run(
            "SELECT p.`id`, p.`slug`, p.`title`, p.`excerpt`, p.`content_json`, p.`price`, p.`published_at`, p.`reading_minutes`,
                    m.`path` AS `cover_path`,
                    SUM(IF(t.`taxonomy` = 'category', 2, 1)) AS `shared`
             FROM `term_relationships` tr1
             JOIN `taxonomies` t ON t.`id` = tr1.`taxonomy_id`
             JOIN `term_relationships` tr2
               ON tr2.`taxonomy_id` = tr1.`taxonomy_id` AND tr2.`entry_id` <> tr1.`entry_id`
             JOIN `entries` p ON p.`id` = tr2.`entry_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE tr1.`entry_id` = ?
               AND " . $typeSql . ' AND ' . PublishedScope::where('p', null) . $localeSql . "
             GROUP BY p.`id`, p.`slug`, p.`title`, p.`excerpt`, p.`content_json`, p.`price`, p.`published_at`, p.`reading_minutes`, m.`path`
             ORDER BY `shared` DESC, p.`published_at` DESC, p.`id` DESC
             LIMIT ?",
            [$postId, ...$typeParams, ...$localeParams, $limit]
        )->fetchAll();
        if (count($related) >= $limit) {
            return $related;
        }

        // Добираем свежими публикациями: лучше три ссылки, чем одна.
        $exclude = array_map(static fn (array $row): int => (int) $row['id'], $related);
        $exclude[] = $postId;
        $placeholders = implode(',', array_fill(0, count($exclude), '?'));

        $extra = $this->db->run(
            "SELECT p.`id`, p.`slug`, p.`title`, p.`excerpt`, p.`content_json`, p.`price`, p.`published_at`, p.`reading_minutes`,
                    m.`path` AS `cover_path`
             FROM `entries` p
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE " . $typeSql . ' AND ' . PublishedScope::where('p', null) . $localeSql . " AND p.`id` NOT IN ($placeholders)
             ORDER BY p.`published_at` DESC, p.`id` DESC
             LIMIT ?",
            [...$typeParams, ...$localeParams, ...$exclude, $limit - count($related)]
        )->fetchAll();

        return array_merge($related, $extra);
    }

    /**
     * Опубликованная запись по id независимо от видимости.
     * Право просмотра проверяет вызывающий код через EntryAccess::canView().
     *
     * @return array<string, mixed>|null
     */
    public function findPublishedAnyVisibilityById(int $id, ?string $type = 'post'): ?array
    {
        $sql = self::PUBLIC_SELECT . "
             WHERE p.`id` = ?
               AND " . PublishedScope::where('p', null, false);
        $params = [$id];

        if ($type !== null) {
            $sql .= ' AND p.`type` = ?';
            $params[] = $type;
        }

        $row = $this->db->run($sql . ' LIMIT 1', $params)->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Время последнего изменения среди опубликованных записей — для lastmod главной.
     */
    public function lastPublishedUpdate(): ?string
    {
        return (new EntryArchive($this->db))->lastUpdate();
    }

    /** Записи для карты сайта: только типы, у которых включён sitemap.
     *
     * @return array<int, array<string, mixed>>
     */
    public function sitemapEntries(): array
    {
        return (new EntryArchive($this->db))->sitemapEntries();
    }

    /** Увеличить счётчик просмотров записи без сдвига даты последней правки. */
    public function incrementViews(int $postId): void
    {
        $this->db->run(
            'UPDATE `entries` SET `views` = `views` + 1, `updated_at` = `updated_at` WHERE `id` = ?',
            [$postId]
        );
    }

    /** Все slug опубликованных записей публичных типов (для проверки внутренних ссылок).
     *
     * @return array<string, true>
     */
    public function publishedSlugs(): array
    {
        $types = array_values(array_map('strval', array_keys(\App\Services\Content\EntryTypes::publicTypes())));
        [$typeSql, $typeParams] = \App\Services\Content\EntryTypes::sqlIn($types, '`type`');

        $slugs = [];
        foreach ($this->db->run(
            "SELECT `slug` FROM `entries` WHERE " . $typeSql . " AND `status` = 'published'
               AND `deleted_at` IS NULL",
            $typeParams
        )->fetchAll() as $row) {
            $slugs[(string) $row['slug']] = true;
        }

        return $slugs;
    }

}
