<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Pagination\Paginator;

/**
 * Таксономии: категории (taxonomy='category') и теги (taxonomy='tag').
 */
final class Taxonomy
{
    private const TAXONOMY = 'taxonomies';

    private const COLUMNS = '`id`, `taxonomy`, `name`, `slug`, `description`, `seo_title`, `seo_description`, `color`, `logo_path`, `created_at`';

    public const CATEGORY = 'category';
    public const TAG = 'tag';

    /**
     * Палитра для ссылки на категорию. Ключ хранится в базе, цвета задаёт тема:
     * светлая в основной палитре, тёмная — в блоке `[data-bs-theme="dark"]`.
     */
    public const COLORS = ['slate', 'green', 'blue', 'amber', 'red', 'violet', 'teal', 'pink'];

    /** Оставить только известный ключ палитры, иначе null («цвет по умолчанию»). */
    public static function normalizeColor(?string $color): ?string
    {
        $color = $color === null ? null : trim($color);

        return ($color !== null && in_array($color, self::COLORS, true)) ? $color : null;
    }

    /**
     * Все элементы таксономии с количеством опубликованных постов.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function all(string $taxonomy): array
    {
        $rows = Db::run(
            "SELECT t.id, t.taxonomy, t.name, t.slug, t.description, t.color, t.logo_path, COUNT(p.id) AS cnt
             FROM `" . self::TAXONOMY . "` t
             LEFT JOIN `term_relationships` tr ON tr.`taxonomy_id` = t.`id`
             LEFT JOIN `posts` p ON p.`id` = tr.`post_id`
                AND p.`type` = 'post' AND p.`status` = 'published'
                AND p.`visibility` = 'public'
                AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
                AND p.`deleted_at` IS NULL
             WHERE t.`taxonomy` = ?
             GROUP BY t.id, t.taxonomy, t.name, t.slug, t.description, t.color, t.logo_path
             ORDER BY t.`name` ASC",
            [$taxonomy]
        )->fetchAll();

        return $rows;
    }

    /**
     * Найти элемент таксономии по slug.
     *
     * @return array<string, mixed>|null
     */
    public static function findBySlug(string $taxonomy, string $slug): ?array
    {
        $row = Db::run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TAXONOMY . "`
             WHERE `taxonomy` = ? AND `slug` = ? LIMIT 1",
            [$taxonomy, $slug]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Опубликованные посты элемента таксономии.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function posts(string $taxonomy, string $slug, int $limit, int $offset = 0): array
    {
        $rows = Db::run(
            "SELECT " . PostSelect::COLUMNS_AUTHOR_COVER . "
             FROM `posts` p
             JOIN `term_relationships` tr ON tr.`post_id` = p.`id`
             JOIN `" . self::TAXONOMY . "` t ON t.`id` = tr.`taxonomy_id`
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE t.`taxonomy` = ? AND t.`slug` = ?
               AND p.`type` = 'post' AND p.`status` = 'published'
               AND p.`visibility` = 'public'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [$taxonomy, $slug, $limit, $offset]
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
    public static function postsPage(string $taxonomy, string $slug, int $limit, int $offset = 0, ?array $condition = null): array
    {
        if ($condition !== null) {
            $visibilityWhere = "p.`type` = 'post' AND " . $condition['sql'];
            $conditionParams = $condition['params'];
        } else {
            $visibilityWhere = "p.`type` = 'post' AND p.`status` = 'published'
               AND p.`visibility` = 'public'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL";
            $conditionParams = [];
        }

        $rows = Db::run(
            "SELECT " . PostSelect::COLUMNS_AUTHOR_COVER . ",
                    COUNT(*) OVER () AS `total`
             FROM `posts` p
             JOIN `term_relationships` tr ON tr.`post_id` = p.`id`
             JOIN `" . self::TAXONOMY . "` t ON t.`id` = tr.`taxonomy_id`
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE t.`taxonomy` = ? AND t.`slug` = ?
               AND " . $visibilityWhere . "
             ORDER BY p.`is_pinned` DESC, p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [$taxonomy, $slug, ...$conditionParams, $limit, $offset]
        )->fetchAll();

        $total = 0;
        $posts = [];
        foreach ((array) $rows as $row) {
            if ($total === 0) {
                $total = (int) ($row['total'] ?? 0);
            }
            unset($row['total']);
            $posts[] = $row;
        }

        // Страница за пределами выдачи: COUNT(*) OVER () вернуть нечего,
        // считаем общее число отдельно, иначе пагинация схлопывается в одну страницу.
        if ($posts === [] && $offset > 0) {
            $total = (int) Db::run(
                "SELECT COUNT(*) FROM `posts` p
                 JOIN `term_relationships` tr ON tr.`post_id` = p.`id`
                 JOIN `" . self::TAXONOMY . "` t ON t.`id` = tr.`taxonomy_id`
                 WHERE t.`taxonomy` = ? AND t.`slug` = ?
                   AND " . $visibilityWhere,
                [$taxonomy, $slug, ...$conditionParams]
            )->fetchColumn();
        }

        return [$posts, $total];
    }

    /**
     * Теги поста.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function forPost(int $postId): array
    {
        $rows = Db::run(
            "SELECT t.id, t.slug, t.name
             FROM `" . self::TAXONOMY . "` t
             JOIN `term_relationships` tr ON tr.`taxonomy_id` = t.`id`
             WHERE tr.`post_id` = ? AND t.`taxonomy` = 'tag'
             ORDER BY t.`name` ASC",
            [$postId]
        )->fetchAll();

        return $rows;
    }

    /**
     * Теги для списка постов — ключ post_id => массив тегов [{id, slug, name}].
     *
     * @param array<int> $postIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function tagsForPosts(array $postIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $postIds))));
        if ($ids === []) {
            return [];
        }

        $in = implode(',', $ids);
        $rows = Db::run(
            "SELECT tr.`post_id`, t.`id`, t.`slug`, t.`name`
             FROM `term_relationships` tr
             JOIN `" . self::TAXONOMY . "` t ON t.`id` = tr.`taxonomy_id`
             WHERE t.`taxonomy` = 'tag' AND tr.`post_id` IN ($in)
             ORDER BY t.`name` ASC"
        )->fetchAll();

        $map = [];
        foreach ((array) $rows as $r) {
            $map[(int) $r['post_id']][] = [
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
    public static function suggestTags(string $query, int $limit = 8): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $like = '%' . addcslashes($query, "\\%_") . '%';
        $limit = Paginator::clampLimit($limit, 8, 20);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::run(
            "SELECT t.`id`, t.`name`, t.`slug`, COUNT(p.`id`) AS `cnt`
             FROM `" . self::TAXONOMY . "` t
             LEFT JOIN `term_relationships` tr ON tr.`taxonomy_id` = t.`id`
             LEFT JOIN `posts` p ON p.`id` = tr.`post_id`
                AND p.`type` = 'post' AND p.`status` = 'published'
                AND p.`visibility` = 'public'
                AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
                AND p.`deleted_at` IS NULL
             WHERE t.`taxonomy` = ?
               AND (t.`name` LIKE ? ESCAPE '\\\\' OR t.`slug` LIKE ? ESCAPE '\\\\')
             GROUP BY t.`id`, t.`name`, t.`slug`
             ORDER BY `cnt` DESC, t.`name` ASC
             LIMIT ?",
            [self::TAG, $like, $like, $limit]
        )->fetchAll();

        return $rows;
    }

    /**
     * Последнее изменение опубликованной записи для каждого термина — для lastmod в sitemap.
     *
     * @return array<string, string> slug => дата изменения
     */
    public static function lastPostUpdateBySlug(string $taxonomy): array
    {
        $rows = Db::run(
            "SELECT t.`slug`, MAX(COALESCE(p.`updated_at`, p.`published_at`)) AS `last_updated`
             FROM `" . self::TAXONOMY . "` t
             LEFT JOIN `term_relationships` tr ON tr.`taxonomy_id` = t.`id`
             LEFT JOIN `posts` p ON p.`id` = tr.`post_id`
                AND p.`type` = 'post' AND p.`status` = 'published'
                AND p.`visibility` = 'public'
                AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
                AND p.`deleted_at` IS NULL
             WHERE t.`taxonomy` = ?
             GROUP BY t.`slug`",
            [$taxonomy]
        )->fetchAll();

        $map = [];
        foreach ((array) $rows as $row) {
            $slug = (string) ($row['slug'] ?? '');
            $value = $row['last_updated'] ?? null;
            if ($slug !== '' && is_string($value) && $value !== '') {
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
    public static function createTaxonomy(
        string $taxonomy,
        string $name,
        ?string $slug = null,
        ?string $description = null,
        ?string $seoTitle = null,
        ?string $seoDescription = null,
        ?string $color = null,
    ): int {
        $slug = ($slug !== null && $slug !== '') ? $slug : \App\Models\Post::makeSlug($name);

        Db::run(
            "INSERT INTO `" . self::TAXONOMY . "` (`taxonomy`, `name`, `slug`, `description`, `seo_title`, `seo_description`, `color`)
             VALUES (?, ?, ?, ?, ?, ?, ?)",
            [
                $taxonomy,
                $name,
                $slug,
                $description,
                self::nullIfEmpty($seoTitle),
                self::nullIfEmpty($seoDescription),
                self::normalizeColor($color),
            ]
        );

        return Db::lastId();
    }

    /**
     * Найти термин по id.
     *
     * @return array<string, mixed>|null
     */
    public static function find(int $id): ?array
    {
        $row = Db::run("SELECT " . self::COLUMNS . " FROM `" . self::TAXONOMY . "` WHERE `id` = ? LIMIT 1", [$id])->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /** Занят ли slug (исключая заданный id). */
    public static function slugExists(string $slug, ?int $excludeId = null): bool
    {
        if ($excludeId !== null) {
            $row = Db::run(
                "SELECT `id` FROM `" . self::TAXONOMY . "` WHERE `slug` = ? AND `id` <> ? LIMIT 1",
                [$slug, $excludeId]
            )->fetch();
        } else {
            $row = Db::run(
                "SELECT `id` FROM `" . self::TAXONOMY . "` WHERE `slug` = ? LIMIT 1",
                [$slug]
            )->fetch();
        }

        return is_array($row) && $row !== [];
    }

    /** Обновить термин. */
    public static function updateTerm(
        int $id,
        string $name,
        string $slug,
        ?string $description,
        ?string $seoTitle = null,
        ?string $seoDescription = null,
        ?string $color = null,
    ): void {
        Db::run(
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
    public static function setLogo(int $id, ?string $path): void
    {
        Db::run(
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
    public static function deleteTerm(int $id): void
    {
        Db::run("DELETE FROM `term_relationships` WHERE `taxonomy_id` = ?", [$id]);
        Db::run("DELETE FROM `" . self::TAXONOMY . "` WHERE `id` = ?", [$id]);
    }

    /** Отвязать все термины поста (теги и категория). */
    /**
     * Id категорий записи (для проверки прав модератора раздела).
     *
     * @return list<int>
     */
    public static function categoryIdsForPost(int $postId): array
    {
        $rows = Db::run(
            "SELECT t.`id`
             FROM `term_relationships` tr
             JOIN `" . self::TAXONOMY . "` t ON t.`id` = tr.`taxonomy_id`
             WHERE tr.`post_id` = ? AND t.`taxonomy` = ?",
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

    public static function detachAll(int $postId): void
    {
        Db::run('DELETE FROM `term_relationships` WHERE `post_id` = ?', [$postId]);
    }

    /**
     * Привязать термины к посту.
     *
     * @param list<int> $termIds
     */
    public static function attach(int $postId, array $termIds): void
    {
        foreach ($termIds as $termId) {
            Db::run(
                'INSERT INTO `term_relationships` (`post_id`, `taxonomy_id`) VALUES (?, ?)',
                [$postId, (int) $termId]
            );
        }
    }

    /** Привязать один термин к посту, игнорируя повтор (INSERT IGNORE). */
    public static function attachIgnore(int $postId, int $termId): void
    {
        Db::run(
            'INSERT IGNORE INTO `term_relationships` (`post_id`, `taxonomy_id`) VALUES (?, ?)',
            [$postId, $termId]
        );
    }

    /**
     * Найти все термины поста с типом таксономии.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function forPostAllTypes(int $postId): array
    {
        $rows = Db::run(
            "SELECT t.id, t.taxonomy, t.name, t.slug, t.color
             FROM `" . self::TAXONOMY . "` t
             JOIN `term_relationships` tr ON tr.`taxonomy_id` = t.`id`
             WHERE tr.`post_id` = ?
             ORDER BY t.`taxonomy` ASC, t.`name` ASC",
            [$postId]
        )->fetchAll();

        return $rows;
    }

    /**
     * Категория для набора постов: [post_id => ['name'=>..,'slug'=>..]].
     *
     * @param array<int> $postIds
     * @return array<int, array{name: string, slug: string, color: ?string}>
     */
    public static function categoryForPosts(array $postIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $postIds))));
        if ($ids === []) {
            return [];
        }

        $in = implode(',', $ids);
        $rows = Db::run(
            "SELECT tr.`post_id`, t.`name`, t.`slug`, t.`color`
             FROM `term_relationships` tr
             JOIN `" . self::TAXONOMY . "` t ON t.`id` = tr.`taxonomy_id`
             WHERE t.`taxonomy` = 'category' AND tr.`post_id` IN ($in)
             ORDER BY t.`name` ASC"
        )->fetchAll();

        $map = [];
        foreach ((array) $rows as $r) {
            $pid = (int) $r['post_id'];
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
    public static function allForExport(): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::run("SELECT " . self::COLUMNS . " FROM `" . self::TAXONOMY . "` ORDER BY `id` ASC")->fetchAll();

        return $rows;
    }

    /**
     * Связи записей с терминами — для экспорта контента.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function relationshipsForExport(): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::run(
            'SELECT `post_id`, `taxonomy_id` FROM `term_relationships`'
        )->fetchAll();

        return $rows;
    }
}
