<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;
use App\Services\Pagination\Paginator;

/**
 * Таксономии: категории (taxonomy='category') и теги (taxonomy='tag').
 */
final class Taxonomy
{
    private const TAXONOMY = 'taxonomies';

    private const COLUMNS = '`id`, `taxonomy`, `locale`, `translation_group`, `name`, `slug`, `description`, `seo_title`, `seo_description`, `color`, `logo_path`, `created_at`';

    public const CATEGORY = 'category';
    public const TAG = 'tag';

    /**
     * Палитра для ссылки на категорию. Ключ хранится в базе, цвета задаёт тема:
     * светлая в основной палитре, тёмная — в блоке `[data-bs-theme="dark"]`.
     */
    public const COLORS = ['slate', 'green', 'blue', 'amber', 'red', 'violet', 'teal', 'pink'];

    public function __construct(private readonly Database $db)
    {
    }

    /** Оставить только известный ключ палитры, иначе null («цвет по умолчанию»). */
    public static function normalizeColor(?string $color): ?string
    {
        $color = $color === null ? null : trim($color);

        return ($color !== null && in_array($color, self::COLORS, true)) ? $color : null;
    }

    /**
     * Термин относится к языку, отличному от запрошенного (fallback).
     *
     * @param array<string, mixed> $term
     */
    public static function isFallbackLocale(array $term): bool
    {
        if (!self::localeEnabled() || !\App\Services\I18n\ContentI18n::isTranslatableTaxonomy((string) ($term['taxonomy'] ?? ''))) {
            return false;
        }

        return \App\Services\I18n\ContentLocale::isFallbackLocale(isset($term['locale']) ? (string) $term['locale'] : null);
    }

    /**
     * SQL-условие языка термина: текущий язык и fallback для непереведённых.
     *
     * @return array{0:string,1:list<string>}
     */
    private static function termLocaleCondition(string $alias = 't', ?string $locale = null, bool $withFallback = true): array
    {
        if (!self::localeEnabled()) {
            $current = \App\Services\I18n\Locales::isProvided($locale)
                ? self::normalizeLocale($locale)
                : \App\Services\I18n\ContentI18n::defaultLocale();

            return [' AND ' . $alias . '.`locale` = ?', [$current]];
        }

        $current = \App\Services\I18n\Locales::isProvided($locale)
            ? self::normalizeLocale($locale)
            : \App\Services\I18n\ContentLocale::current();
        $default = \App\Services\I18n\ContentI18n::defaultLocale();
        if ($current === $default || !$withFallback || !\App\Services\I18n\ContentI18n::fallbackEnabled()) {
            return [' AND ' . $alias . '.`locale` = ?', [$current]];
        }

        return [
            ' AND (' . $alias . '.`locale` = ? OR (' . $alias . '.`locale` = ?'
            . ' AND (' . $alias . '.`translation_group` IS NULL'
            . ' OR NOT EXISTS (SELECT 1 FROM `taxonomies` tr2 WHERE tr2.`translation_group` = ' . $alias . '.`translation_group`'
            . ' AND tr2.`taxonomy` = ' . $alias . '.`taxonomy` AND tr2.`locale` = ?))))',
            [$current, $default, $current],
        ];
    }

    /**
     * Все элементы таксономии с количеством опубликованных постов.
     *
     * @return array<int, array<string, mixed>>
     */
    public function all(string $taxonomy, ?string $locale = null): array
    {
        [$localeSql, $localeParams] = self::termLocaleCondition('t', $locale, true);
        [$postLocaleSql, $postLocaleParams] = EntryQuery::localeCondition('p');
        $rows = $this->db->run(
            "SELECT t.id, t.taxonomy, t.locale, t.translation_group, t.name, t.slug, t.description, t.color, t.logo_path, COUNT(p.id) AS cnt
             FROM `" . self::TAXONOMY . "` t
             LEFT JOIN `term_relationships` tr ON tr.`taxonomy_id` = t.`id`
             LEFT JOIN `entries` p ON p.`id` = tr.`entry_id`
                AND " . PublishedScope::where() . $postLocaleSql . "
             WHERE t.`taxonomy` = ?" . $localeSql . "
             GROUP BY t.id, t.taxonomy, t.locale, t.translation_group, t.name, t.slug, t.description, t.color, t.logo_path
             ORDER BY t.`name` ASC",
            [...$postLocaleParams, $taxonomy, ...$localeParams]
        )->fetchAll();

        return $rows;
    }

    /**
     * Количество терминов по языкам.
     *
     * @return array<string, array{categories:int, tags:int, total:int}>
     */
    public function activeCountsByLocale(): array
    {
        $rows = $this->db->run(
            "SELECT `locale`,
                    COALESCE(SUM(`taxonomy` = 'category'), 0) AS `categories`,
                    COALESCE(SUM(`taxonomy` = 'tag'), 0) AS `tags`,
                    COUNT(*) AS `total`
             FROM `" . self::TAXONOMY . "`
             GROUP BY `locale`"
        )->fetchAll();

        $result = [];
        foreach ((array) $rows as $row) {
            $locale = (string) ($row['locale'] ?? '');
            if ($locale !== '') {
                $result[$locale] = [
                    'categories' => (int) ($row['categories'] ?? 0),
                    'tags' => (int) ($row['tags'] ?? 0),
                    'total' => (int) ($row['total'] ?? 0),
                ];
            }
        }

        return $result;
    }

    /**
     * Все термины для админки: без языка или с фильтром по конкретному языку.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allForAdmin(string $taxonomy, ?string $locale = null, bool $missingTranslation = false): array
    {
        $where = 'WHERE t.`taxonomy` = ?';
        $params = [$taxonomy];
        if (\App\Services\I18n\Locales::isProvided($locale)) {
            $where .= ' AND t.`locale` = ?';
            $params[] = self::normalizeLocale($locale);
        }
        if ($missingTranslation) {
            $current = self::normalizeLocale($locale);
            $others = array_values(array_filter(
                \App\Services\I18n\ContentI18n::contentLocales(),
                static fn (string $code): bool => $code !== $current
            ));
            if ($others !== []) {
                $placeholders = implode(',', array_fill(0, count($others), '?'));
                $where .= " AND (t.`translation_group` IS NULL OR t.`translation_group` = '' OR NOT EXISTS (
                            SELECT 1 FROM `" . self::TAXONOMY . "` mt
                            WHERE mt.`taxonomy` = t.`taxonomy`
                              AND mt.`translation_group` = t.`translation_group`
                              AND mt.`locale` IN ({$placeholders})
                        ))";
                $params = array_merge($params, $others);
            }
        }

        $rows = $this->db->run(
            "SELECT t.id, t.taxonomy, t.locale, t.translation_group, t.name, t.slug, t.description, t.color, t.logo_path,
                    (SELECT COUNT(*) FROM `term_relationships` tr
                       JOIN `entries` p ON p.`id` = tr.`entry_id`
                      WHERE tr.`taxonomy_id` = t.`id` AND " . PublishedScope::where() . ") AS cnt
             FROM `" . self::TAXONOMY . "` t
             " . $where . "
             ORDER BY t.`name` ASC, t.`id` ASC",
            $params
        )->fetchAll();

        return $rows;
    }

    /**
     * Найти элемент таксономии по slug с учётом языка и fallback.
     *
     * @return array<string, mixed>|null
     */
    public function findBySlug(string $taxonomy, string $slug, ?string $locale = null): ?array
    {
        if (!\App\Services\I18n\ContentI18n::isTranslatableTaxonomy($taxonomy)) {
            return $this->findBySlugExact($taxonomy, $slug, null);
        }

        if (!\App\Services\I18n\ContentI18n::enabled()) {
            $target = \App\Services\I18n\Locales::isProvided($locale)
                ? self::normalizeLocale($locale)
                : \App\Services\I18n\ContentI18n::defaultLocale();

            return $this->findBySlugExact($taxonomy, $slug, $target);
        }

        $localized = self::localeEnabled();
        if (!$localized) {
            return $this->findBySlugExact($taxonomy, $slug, null);
        }

        $current = \App\Services\I18n\Locales::isProvided($locale)
            ? self::normalizeLocale($locale)
            : \App\Services\I18n\ContentLocale::current();
        $found = $this->findBySlugExact($taxonomy, $slug, $current);
        if ($found !== null) {
            return $found;
        }

        $default = \App\Services\I18n\ContentI18n::defaultLocale();
        if ($current !== $default && \App\Services\I18n\ContentI18n::fallbackEnabled()) {
            return $this->findBySlugExact($taxonomy, $slug, $default);
        }

        return null;
    }

    /**
     * Найти термины таксономии по набору slug одним запросом.
     *
     * Возвращает карту slug => строка (первое совпадение по id). Язык
     * учитывается так же, как в findBySlug(): для переводимых таксономий —
     * текущий язык, затем (при fallback) язык по умолчанию; для остальных
     * условие по языку не ставится.
     *
     * @param list<string> $slugs
     * @return array<string, array<string, mixed>>
     */
    public function findBySlugs(string $taxonomy, array $slugs): array
    {
        $slugs = array_values(array_unique(array_filter($slugs, static fn (string $slug): bool => $slug !== '')));
        if ($slugs === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($slugs), '?'));
        $sql = 'SELECT ' . self::COLUMNS . ' FROM `' . self::TAXONOMY . '`
                WHERE `taxonomy` = ? AND `slug` IN (' . $placeholders . ')';
        $params = [$taxonomy, ...$slugs];
        $orderSql = '';
        $orderParams = [];

        if (\App\Services\I18n\ContentI18n::isTranslatableTaxonomy($taxonomy)) {
            if (!\App\Services\I18n\ContentI18n::enabled()) {
                $sql .= ' AND `locale` = ?';
                $params[] = self::normalizeLocale(null);
            } elseif (self::localeEnabled()) {
                $current = \App\Services\I18n\ContentLocale::current();
                $default = \App\Services\I18n\ContentI18n::defaultLocale();
                if ($current !== $default && \App\Services\I18n\ContentI18n::fallbackEnabled()) {
                    $sql .= ' AND `locale` IN (?, ?)';
                    $params[] = $current;
                    $params[] = $default;
                    $orderSql = ' ORDER BY CASE WHEN `locale` = ? THEN 0 ELSE 1 END, `id` ASC';
                    $orderParams[] = $current;
                } else {
                    $sql .= ' AND `locale` = ?';
                    $params[] = $current;
                }
            }
        }

        if ($orderSql === '') {
            $orderSql = ' ORDER BY `id` ASC';
        }

        $rows = $this->db->run($sql . $orderSql, [...$params, ...$orderParams])->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $slug = (string) ($row['slug'] ?? '');
            if ($slug !== '' && !isset($result[$slug])) {
                $result[$slug] = $row;
            }
        }

        return $result;
    }

    /**
     * Найти термины таксономии по набору slug точно в указанной локали
     * одним запросом (null — без фильтра языка), как findBySlugExact().
     *
     * @param list<string> $slugs
     * @return array<string, array<string, mixed>>
     */
    public function findBySlugsExact(string $taxonomy, array $slugs, ?string $locale = null): array
    {
        $slugs = array_values(array_unique(array_filter($slugs, static fn (string $slug): bool => $slug !== '')));
        if ($slugs === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($slugs), '?'));
        $sql = 'SELECT ' . self::COLUMNS . ' FROM `' . self::TAXONOMY . '`
                WHERE `taxonomy` = ? AND `slug` IN (' . $placeholders . ')';
        $params = [$taxonomy, ...$slugs];
        if (\App\Services\I18n\Locales::isProvided($locale)) {
            $sql .= ' AND `locale` = ?';
            $params[] = self::normalizeLocale($locale);
        }
        $sql .= ' ORDER BY `id` ASC';

        $rows = $this->db->run($sql, $params)->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $slug = (string) ($row['slug'] ?? '');
            if ($slug !== '' && !isset($result[$slug])) {
                $result[$slug] = $row;
            }
        }

        return $result;
    }

    /**
     * Найти термин точно в указанной локали (null — без фильтра языка).
     *
     * @return array<string, mixed>|null
     */
    public function findBySlugExact(string $taxonomy, string $slug, ?string $locale = null): ?array
    {
        $sql = "SELECT " . self::COLUMNS . " FROM `" . self::TAXONOMY . "`
                WHERE `taxonomy` = ? AND `slug` = ?";
        $params = [$taxonomy, $slug];
        if (\App\Services\I18n\Locales::isProvided($locale)) {
            $sql .= ' AND `locale` = ?';
            $params[] = self::normalizeLocale($locale);
        }
        $sql .= ' LIMIT 1';

        $row = $this->db->run($sql, $params)->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Опубликованные посты элемента таксономии.
     *
     * @return array<int, array<string, mixed>>
     */
    public function posts(string $taxonomy, string $slug, int $limit, int $offset = 0, ?int $termId = null): array
    {
        [$localeSql, $localeParams] = EntryQuery::localeCondition('p');
        if ($termId !== null && $termId > 0) {
            $termSql = 't.`id` = ?';
            $termParams = [$termId];
        } else {
            $termSql = 't.`taxonomy` = ? AND t.`slug` = ?';
            $termParams = [$taxonomy, $slug];
        }

        [$typeSql, $typeParams] = \App\Services\Content\EntryTypes::feedSql();
        $rows = $this->db->run(
            "SELECT " . EntrySelect::COLUMNS_AUTHOR_COVER . "
             FROM `entries` p
             JOIN `term_relationships` tr ON tr.`entry_id` = p.`id`
             JOIN `" . self::TAXONOMY . "` t ON t.`id` = tr.`taxonomy_id`
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE " . $termSql . "
               AND " . $typeSql . " AND " . PublishedScope::where('p', null) . $localeSql . "
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [...$termParams, ...$typeParams, ...$localeParams, $limit, $offset]
        )->fetchAll();

        return $rows;
    }

    /**
     * Посты таксономии вместе с общим числом — одним запросом.
     *
     * Тот же JOIN и WHERE, что и отдельный COUNT: число строк после JOIN
     * совпадает с COUNT(p.id), потому что пост связан с категорией/тегом
     * ровно одной записью term_relationships (dup-строк не бывает).
     *
     * @param array{sql: string, params: array<int, mixed>}|null $condition условие видимости;
     *        null — только публичные записи
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public function postsPage(string $taxonomy, string $slug, int $limit, int $offset = 0, ?array $condition = null, ?int $termId = null): array
    {
        [$typeSql, $typeParams] = \App\Services\Content\EntryTypes::feedSql();
        if ($condition !== null) {
            $visibilityWhere = $typeSql . ' AND ' . $condition['sql'];
            $conditionParams = [...$typeParams, ...$condition['params']];
        } else {
            $visibilityWhere = $typeSql . ' AND ' . PublishedScope::where('p', null);
            $conditionParams = $typeParams;
        }

        [$localeSql, $localeParams] = EntryQuery::localeCondition('p');
        $visibilityWhere .= $localeSql;
        $conditionParams = [...$conditionParams, ...$localeParams];
        if ($termId !== null && $termId > 0) {
            $termSql = 't.`id` = ?';
            $termParams = [$termId];
        } else {
            $termSql = 't.`taxonomy` = ? AND t.`slug` = ?';
            $termParams = [$taxonomy, $slug];
        }

        $rows = $this->db->run(
            "SELECT " . EntrySelect::COLUMNS_AUTHOR_COVER . ",
                    COUNT(*) OVER () AS `total`
             FROM `entries` p
             JOIN `term_relationships` tr ON tr.`entry_id` = p.`id`
             JOIN `" . self::TAXONOMY . "` t ON t.`id` = tr.`taxonomy_id`
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE " . $termSql . "
               AND " . $visibilityWhere . "
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [...$termParams, ...$conditionParams, $limit, $offset]
        )->fetchAll();

        $total = 0;
        $entries = [];
        foreach ((array) $rows as $row) {
            if ($total === 0) {
                $total = (int) ($row['total'] ?? 0);
            }
            unset($row['total']);
            $entries[] = $row;
        }

        // Страница за пределами выдачи: COUNT(*) OVER () вернуть нечего,
        // считаем общее число отдельно, иначе пагинация схлопывается в одну страницу.
        if ($entries === [] && $offset > 0) {
            $total = (int) $this->db->run(
                "SELECT COUNT(*) FROM `entries` p
                 JOIN `term_relationships` tr ON tr.`entry_id` = p.`id`
                 JOIN `" . self::TAXONOMY . "` t ON t.`id` = tr.`taxonomy_id`
                 WHERE " . $termSql . "
                   AND " . $visibilityWhere,
                [...$termParams, ...$conditionParams]
            )->fetchColumn();
        }

        return [$entries, $total];
    }

    /**
     * Теги поста.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forPost(int $postId): array
    {
        $rows = $this->db->run(
            "SELECT t.id, t.slug, t.name
             FROM `" . self::TAXONOMY . "` t
             JOIN `term_relationships` tr ON tr.`taxonomy_id` = t.`id`
             WHERE tr.`entry_id` = ? AND t.`taxonomy` = 'tag'
             ORDER BY t.`name` ASC",
            [$postId]
        )->fetchAll();

        return $rows;
    }

    /**
     * Теги для списка постов — ключ entry_id => массив тегов [{id, slug, name}].
     *
     * @param array<int> $postIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function tagsForPosts(array $postIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $postIds))));
        if ($ids === []) {
            return [];
        }

        $in = implode(',', $ids);
        $rows = $this->db->run(
            "SELECT tr.`entry_id` AS `entry_id`, t.`id`, t.`slug`, t.`name`
             FROM `term_relationships` tr
             JOIN `" . self::TAXONOMY . "` t ON t.`id` = tr.`taxonomy_id`
             WHERE t.`taxonomy` = 'tag' AND tr.`entry_id` IN ($in)
             ORDER BY t.`name` ASC"
        )->fetchAll();

        $map = [];
        foreach ((array) $rows as $r) {
            $map[(int) $r['entry_id']][] = [
                'id' => (int) $r['id'],
                'slug' => (string) $r['slug'],
                'name' => (string) $r['name'],
            ];
        }

        return $map;
    }

    /**
     * Подсказки тегов для поля ввода: существующие метки по вхождению строки.
     *
     * @return array<int, array<string, mixed>>
     */
    public function suggestTags(string $query, int $limit = 8, ?string $locale = null): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $like = '%' . addcslashes($query, "\\%_") . '%';
        $limit = Paginator::clampLimit($limit, 8, 20);
        [$localeSql, $localeParams] = self::termLocaleCondition('t', $locale, false);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run(
            "SELECT t.`id`, t.`name`, t.`slug`, COUNT(p.`id`) AS `cnt`
             FROM `" . self::TAXONOMY . "` t
             LEFT JOIN `term_relationships` tr ON tr.`taxonomy_id` = t.`id`
             LEFT JOIN `entries` p ON p.`id` = tr.`entry_id`
                AND " . PublishedScope::where() . "
             WHERE t.`taxonomy` = ?" . $localeSql . "
               AND (t.`name` LIKE ? ESCAPE '\\\\' OR t.`slug` LIKE ? ESCAPE '\\\\')
             GROUP BY t.`id`, t.`name`, t.`slug`
             ORDER BY `cnt` DESC, t.`name` ASC
             LIMIT ?",
            [self::TAG, ...$localeParams, $like, $like, $limit]
        )->fetchAll();

        return $rows;
    }

    /**
     * Последнее изменение опубликованной записи для каждого термина — для lastmod в sitemap.
     *
     * Агрегация идёт по id термина: у одноимённых рубрик и тегов разных языков
     * свои даты обновления.
     *
     * @return array<int, string> id термина => дата изменения
     */
    public function lastPostUpdateById(string $taxonomy): array
    {
        $rows = $this->db->run(
            "SELECT t.`id`, MAX(COALESCE(p.`updated_at`, p.`published_at`)) AS `last_updated`
             FROM `" . self::TAXONOMY . "` t
             LEFT JOIN `term_relationships` tr ON tr.`taxonomy_id` = t.`id`
             LEFT JOIN `entries` p ON p.`id` = tr.`entry_id`
                AND " . PublishedScope::where() . "
             WHERE t.`taxonomy` = ?
             GROUP BY t.`id`",
            [$taxonomy]
        )->fetchAll();

        $map = [];
        foreach ((array) $rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $value = $row['last_updated'] ?? null;
            if ($id > 0 && is_string($value) && $value !== '') {
                $map[$id] = $value;
            }
        }

        return $map;
    }

    /**
     * Устаревший вариант по slug: оставлен для совместимости вызовов.
     *
     * @return array<string, string>
     * @deprecated Используйте lastPostUpdateById().
     */
    public function lastPostUpdateBySlug(string $taxonomy): array
    {
        $map = [];
        foreach ($this->lastPostUpdateById($taxonomy) as $id => $value) {
            $term = $this->find($id);
            $slug = (string) ($term['slug'] ?? '');
            if ($slug !== '') {
                $map[$slug] = $value;
            }
        }

        return $map;
    }

    /**
     * Создать элемент таксономии, возвращает id.
     *
     * @param ?string $seoTitle переопределение title страницы (null — собрать автоматически)
     * @param ?string $seoDescription переопределение meta description (null — из description)
     */
    public function createTaxonomy(
        string $taxonomy,
        string $name,
        ?string $slug = null,
        ?string $description = null,
        ?string $seoTitle = null,
        ?string $seoDescription = null,
        ?string $color = null,
        ?string $locale = null,
        ?string $translationGroup = null,
    ): int {
        $slug = ($slug !== null && $slug !== '') ? $slug : \App\Models\Entry::makeSlug($name);
        $locale = self::normalizeLocale($locale);
        $group = trim((string) ($translationGroup ?? ''));
        if ($group === '') {
            $group = self::newTranslationGroup();
        }

        $this->db->run(
            "INSERT INTO `" . self::TAXONOMY . "` (`taxonomy`, `locale`, `translation_group`, `name`, `slug`, `description`, `seo_title`, `seo_description`, `color`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $taxonomy,
                $locale,
                $group,
                $name,
                $slug,
                $description,
                self::nullIfEmpty($seoTitle),
                self::nullIfEmpty($seoDescription),
                self::normalizeColor($color),
            ]
        );

        return $this->db->lastId();
    }

    public static function newTranslationGroup(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Назначить группу перевода существующему термину, если её ещё нет. */
    public function ensureTranslationGroup(int $id): string
    {
        $current = $this->db->run(
            'SELECT `translation_group` FROM `' . self::TAXONOMY . '` WHERE `id` = ? LIMIT 1',
            [$id]
        )->fetchColumn();
        if (is_string($current) && $current !== '') {
            return $current;
        }

        $group = self::newTranslationGroup();
        $this->db->run(
            'UPDATE `' . self::TAXONOMY . '` SET `translation_group` = ? WHERE `id` = ?',
            [$group, $id]
        );

        return $group;
    }

    /**
     * Все переводы группы терминов одного типа таксономии.
     *
     * @return array<int, array<string, mixed>>
     */
    public function translationsForGroup(string $group, string $taxonomy): array
    {
        if (trim($group) === '') {
            return [];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run(
            "SELECT `id`, `taxonomy`, `locale`, `translation_group`, `name`, `slug`
             FROM `" . self::TAXONOMY . "`
             WHERE `translation_group` = ? AND `taxonomy` = ?
             ORDER BY `locale` ASC, `id` ASC",
            [$group, $taxonomy]
        )->fetchAll();

        return $rows;
    }

    /**
     * Перевод термина той же группы на указанный язык.
     *
     * @return array<string, mixed>|null
     */
    public function translationInGroup(string $group, string $taxonomy, string $locale): ?array
    {
        if (trim($group) === '') {
            return null;
        }

        $row = $this->db->run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TAXONOMY . "`
             WHERE `translation_group` = ? AND `taxonomy` = ? AND `locale` = ?
             ORDER BY `id` ASC LIMIT 1",
            [$group, $taxonomy, self::normalizeLocale($locale)]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Языки, в которых есть перевод для каждой группы из списка терминов.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<string, list<string>>
     */
    public function translationLocalesByGroup(array $items, string $taxonomy): array
    {
        $groups = [];
        foreach ($items as $item) {
            $group = trim((string) ($item['translation_group'] ?? ''));
            if ($group !== '') {
                $groups[$group] = $group;
            }
        }
        if ($groups === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($groups), '?'));
        $rows = $this->db->run(
            "SELECT DISTINCT `translation_group`, `locale`
             FROM `" . self::TAXONOMY . "`
             WHERE `taxonomy` = ? AND `translation_group` IN ({$placeholders})",
            array_merge([$taxonomy], array_values($groups))
        )->fetchAll();

        $result = [];
        foreach ((array) $rows as $row) {
            $group = (string) ($row['translation_group'] ?? '');
            $locale = (string) ($row['locale'] ?? '');
            if ($group !== '' && $locale !== '') {
                $result[$group][] = $locale;
            }
        }

        return $result;
    }

    /**
     * Id всех терминов группы переводов (для инвалидации кэша).
     *
     * @return list<int>
     */
    public function translationGroupIds(string $group, string $taxonomy): array
    {
        if (trim($group) === '') {
            return [];
        }
        $rows = $this->db->run(
            "SELECT `id` FROM `" . self::TAXONOMY . "` WHERE `translation_group` = ? AND `taxonomy` = ?",
            [$group, $taxonomy]
        )->fetchAll();

        return array_values(array_map(static fn (array $row): int => (int) $row['id'], (array) $rows));
    }

    private static function localeEnabled(): bool
    {
        return \App\Services\I18n\ContentI18n::enabled()
            && count(\App\Services\I18n\ContentI18n::contentLocales()) > 1;
    }

    private static function normalizeLocale(?string $locale): string
    {
        return \App\Services\I18n\Locales::canonical((string) ($locale ?? ''))
            ?? \App\Services\I18n\ContentI18n::defaultLocale();
    }

    /**
     * Найти термин по id.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $row = $this->db->run("SELECT " . self::COLUMNS . " FROM `" . self::TAXONOMY . "` WHERE `id` = ? LIMIT 1", [$id])->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Привести id рубрики к языку записи: тот же термин, его перевод из группы
     * либо (если перевода нет) термин языка по умолчанию как fallback.
     *
     * Чужая рубрика без перевода и без права fallback не принимается.
     */
    public function categoryForLocale(int $categoryId, string $locale): ?int
    {
        if ($categoryId < 1) {
            return null;
        }

        $term = $this->find($categoryId);
        if ($term === null || (string) ($term['taxonomy'] ?? '') !== self::CATEGORY) {
            return null;
        }

        if (!\App\Services\I18n\ContentI18n::enabled()
            || !\App\Services\I18n\ContentI18n::isTranslatableTaxonomy(self::CATEGORY)) {
            return (int) $term['id'];
        }

        $target = \App\Services\I18n\Locales::canonical($locale) ?? \App\Services\I18n\ContentI18n::defaultLocale();
        $termLocale = \App\Services\I18n\Locales::canonical((string) ($term['locale'] ?? ''))
            ?? \App\Services\I18n\ContentI18n::defaultLocale();
        if ($termLocale === $target) {
            return (int) $term['id'];
        }

        $group = trim((string) ($term['translation_group'] ?? ''));
        if ($group !== '') {
            $translated = $this->translationInGroup($group, self::CATEGORY, $target);
            if ($translated !== null) {
                return (int) $translated['id'];
            }
        }

        if ($termLocale === \App\Services\I18n\ContentI18n::defaultLocale()
            && \App\Services\I18n\ContentI18n::fallbackEnabled()) {
            return (int) $term['id'];
        }

        return null;
    }

    /** Занят ли slug в этом типе таксономии и языке (исключая заданный id). */
    public function slugExists(string $slug, ?int $excludeId = null, ?string $locale = null, ?string $taxonomy = null): bool
    {
        $sql = "SELECT `id` FROM `" . self::TAXONOMY . "` WHERE `slug` = ? AND `locale` = ?";
        $params = [$slug, self::normalizeLocale($locale)];
        if ($taxonomy !== null && $taxonomy !== '') {
            $sql .= ' AND `taxonomy` = ?';
            $params[] = $taxonomy;
        }
        if ($excludeId !== null) {
            $sql .= ' AND `id` <> ?';
            $params[] = $excludeId;
        }
        $sql .= ' LIMIT 1';

        $row = $this->db->run($sql, $params)->fetch();

        return is_array($row) && $row !== [];
    }

    /** Обновить термин. */
    public function updateTerm(
        int $id,
        string $name,
        string $slug,
        ?string $description,
        ?string $seoTitle = null,
        ?string $seoDescription = null,
        ?string $color = null,
    ): void {
        $this->db->run(
            "UPDATE `" . self::TAXONOMY . "`
             SET `name` = ?, `slug` = ?, `description` = ?, `seo_title` = ?, `seo_description` = ?, `color` = ?
             WHERE `id` = ?",
            [
                $name,
                $slug,
                $description,
                self::nullIfEmpty($seoTitle),
                self::nullIfEmpty($seoDescription),
                self::normalizeColor($color),
                $id,
            ]
        );
    }

    /** Сохранить или снять логотип категории. */
    public function setLogo(int $id, ?string $path): void
    {
        $this->db->run(
            "UPDATE `" . self::TAXONOMY . "` SET `logo_path` = ? WHERE `id` = ?",
            [self::nullIfEmpty($path), $id]
        );
    }
    /** Пустая строка из формы — это «не задано», а не пустое значение в базе. */
    private static function nullIfEmpty(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return ($value === null || $value === '') ? null : $value;
    }

    /** Удалить термин вместе со связями с постами. */
    public function deleteTerm(int $id): void
    {
        $this->db->run("DELETE FROM `term_relationships` WHERE `taxonomy_id` = ?", [$id]);
        $this->db->run("DELETE FROM `" . self::TAXONOMY . "` WHERE `id` = ?", [$id]);
    }

    /** Отвязать все термины поста (теги и категория). */
    /**
     * Id категорий записи (для проверки прав модератора раздела).
     *
     * @return list<int>
     */
    public function categoryIdsForPost(int $postId): array
    {
        $rows = $this->db->run(
            "SELECT t.`id`
             FROM `term_relationships` tr
             JOIN `" . self::TAXONOMY . "` t ON t.`id` = tr.`taxonomy_id`
             WHERE tr.`entry_id` = ? AND t.`taxonomy` = ?",
            [$postId, self::CATEGORY]
        )->fetchAll();

        $ids = [];
        foreach ((array) $rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    public function detachAll(int $postId): void
    {
        $this->db->run('DELETE FROM `term_relationships` WHERE `entry_id` = ?', [$postId]);
    }

    /**
     * Привязать термины к посту.
     *
     * @param list<int> $termIds
     */
    public function attach(int $postId, array $termIds): void
    {
        foreach ($termIds as $termId) {
            $this->db->run(
                'INSERT INTO `term_relationships` (`entry_id`, `taxonomy_id`) VALUES (?, ?)',
                [$postId, (int) $termId]
            );
        }
    }

    /** Привязать один термин к посту, игнорируя повтор (INSERT IGNORE). */
    public function attachIgnore(int $postId, int $termId): void
    {
        $this->db->run(
            'INSERT IGNORE INTO `term_relationships` (`entry_id`, `taxonomy_id`) VALUES (?, ?)',
            [$postId, $termId]
        );
    }

    /**
     * Найти все термины поста с типом таксономии.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forPostAllTypes(int $postId): array
    {
        $rows = $this->db->run(
            "SELECT t.id, t.taxonomy, t.locale, t.translation_group, t.name, t.slug, t.description, t.seo_title, t.seo_description, t.color
             FROM `" . self::TAXONOMY . "` t
             JOIN `term_relationships` tr ON tr.`taxonomy_id` = t.`id`
             WHERE tr.`entry_id` = ?
             ORDER BY t.`taxonomy` ASC, t.`name` ASC",
            [$postId]
        )->fetchAll();

        return $rows;
    }

    /**
     * Категория для набора постов: [entry_id => ['name'=>..,'slug'=>..]].
     *
     * @param array<int> $postIds
     * @return array<int, array{name: string, slug: string, color: ?string}>
     */
    public function categoryForPosts(array $postIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $postIds))));
        if ($ids === []) {
            return [];
        }

        $in = implode(',', $ids);
        $rows = $this->db->run(
            "SELECT tr.`entry_id` AS `entry_id`, t.`name`, t.`slug`, t.`color`
             FROM `term_relationships` tr
             JOIN `" . self::TAXONOMY . "` t ON t.`id` = tr.`taxonomy_id`
             WHERE t.`taxonomy` = 'category' AND tr.`entry_id` IN ($in)
             ORDER BY t.`name` ASC"
        )->fetchAll();

        $map = [];
        foreach ((array) $rows as $r) {
            $pid = (int) $r['entry_id'];
            if (!isset($map[$pid])) {
                $map[$pid] = [
                    'name' => (string) $r['name'],
                    'slug' => (string) $r['slug'],
                    'color' => self::normalizeColor(isset($r['color']) ? (string) $r['color'] : null),
                ];
            }
        }

        return $map;
    }

    /**
     * Все термины в исходном порядке — для экспорта контента.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allForExport(): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run("SELECT " . self::COLUMNS . " FROM `" . self::TAXONOMY . "` ORDER BY `id` ASC")->fetchAll();

        return $rows;
    }

    /**
     * Связи записей с терминами — для экспорта контента.
     *
     * @return array<int, array<string, mixed>>
     */
    public function relationshipsForExport(): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run(
            'SELECT `entry_id` AS `entry_id`, `taxonomy_id` FROM `term_relationships`'
        )->fetchAll();

        return $rows;
    }
}
