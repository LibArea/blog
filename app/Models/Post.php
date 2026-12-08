<?php

declare(strict_types=1);

namespace App\Models;

use Hleb\Base\Model;
use Hleb\Static\DB;
use App\Services\Security\SigningKey;

/**
 * Записи: посты и страницы.
 */
final class Post extends Model
{
    private const PUBLIC_SELECT = "SELECT p.*, u.username AS author_name, m.`path` AS cover_path
        FROM `posts` p
        LEFT JOIN `users` u ON u.`id` = p.`author_id`
        LEFT JOIN `media` m ON m.`id` = p.`cover_id`";

    /**
     * Пути, занятые маршрутами приложения. Пост в корне (`/{slug}`) не может
     * занимать их: иначе он недоступен, а сайт отдаёт чужую страницу.
     */
    private const RESERVED_SLUGS = [
        'admin', 'login', 'logout', 'register', 'account', 'forgot', 'reset',
        'search', 'archive', 'categories', 'category', 'tag', 'comment',
        'feed', 'robots', 'sitemap', 'maintenance', 'lang', 'preview',
        'install', 'assets', 'uploads', 'hlresource', 'index',
    ];

    public static function countPublished(): int
    {
        return (int) DB::run(
            "SELECT COUNT(*) FROM `posts`
             WHERE `type` = 'post' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL"
        )->fetchColumn();
    }

    public static function latestPublished(int $limit, int $offset = 0): array
    {
        $rows = DB::run(
            self::PUBLIC_SELECT . "
             WHERE p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL
             ORDER BY p.`published_at` DESC
             LIMIT ? OFFSET ?",
            [$limit, $offset]
        )->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    public static function findBySlug(string $slug): ?array
    {
        $row = DB::run(
            "SELECT p.*, u.username AS author_name, m.`path` AS cover_path
             FROM `posts` p
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL AND p.`slug` = ?
             LIMIT 1",
            [$slug]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Запись по id без ограничений по статусу — для админки.
     *
     * @return array<string, mixed>|null
     */
    public static function findById(int $id): ?array
    {
        $row = DB::run(
            "SELECT p.*, u.username AS author_name, m.`path` AS cover_path
             FROM `posts` p
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE p.`id` = ? AND p.`deleted_at` IS NULL
             LIMIT 1",
            [$id]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }
    public static function findPageBySlug(string $slug): ?array
    {
        $row = DB::run(
            "SELECT * FROM `posts`
             WHERE `type` = 'page' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL AND `slug` = ?
             LIMIT 1",
            [$slug]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    public static function countSearch(string $query): int
    {
        if (self::useFulltext($query)) {
            $stmt = DB::run(
                "SELECT COUNT(*) FROM `posts`
                 WHERE `type` = 'post' AND `status` = 'published'
                   AND `published_at` IS NOT NULL AND `published_at` <= NOW()
                   AND `deleted_at` IS NULL
                   AND MATCH(`search_text`) AGAINST (?)",
                [$query]
            );

            return (int) $stmt->fetchColumn();
        }

        $like = '%' . self::escapeLike($query) . '%';

        return (int) DB::run(
            "SELECT COUNT(*) FROM `posts`
             WHERE `type` = 'post' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL
               AND (title LIKE ? ESCAPE '\\\\' OR excerpt LIKE ? ESCAPE '\\\\')",
            [$like, $like]
        )->fetchColumn();
    }

    public static function search(string $query, int $limit, int $offset = 0): array
    {
        if (self::useFulltext($query)) {
            $rows = DB::run(
                self::PUBLIC_SELECT . "
                 WHERE p.`type` = 'post' AND p.`status` = 'published'
                   AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
                   AND p.`deleted_at` IS NULL
                   AND MATCH(p.`search_text`) AGAINST (?)
                 ORDER BY p.`published_at` DESC
                 LIMIT ? OFFSET ?",
                [$query, $limit, $offset]
            )->fetchAll();

            return is_array($rows) ? $rows : [];
        }

        $like = '%' . self::escapeLike($query) . '%';

        $rows = DB::run(
            self::PUBLIC_SELECT . "
             WHERE p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL
               AND (p.`title` LIKE ? ESCAPE '\\\\' OR p.`excerpt` LIKE ? ESCAPE '\\\\')
             ORDER BY p.`published_at` DESC
             LIMIT ? OFFSET ?",
            [$like, $like, $limit, $offset]
        )->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    /**
     * Использовать ли FULLTEXT: ngram-парсер требует ≥2 символов.
     * Короткие запросы (1 символ) обрабатываются экранированным LIKE.
     */
    private static function useFulltext(string $query): bool
    {
        return mb_strlen(trim($query)) >= 2;
    }

    /**
     * Экранирует спецсимволы LIKE, чтобы «100%» искал дословно,
     * а не как любую строку.
     */
    public static function escapeLike(string $value): string
    {
        return addcslashes($value, "\\%_");
    }

    /** Список годов и месяцев публикаций для архива. */
    public static function archiveMonths(): array
    {
        $rows = DB::run(
            "SELECT YEAR(published_at) AS `year`, MONTH(published_at) AS `month`, COUNT(*) AS `cnt`
             FROM `posts`
             WHERE `type` = 'post' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL
             GROUP BY YEAR(published_at), MONTH(published_at)
             ORDER BY `year` DESC, `month` DESC"
        )->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    /** Посты за конкретный месяц. */
    public static function byYearMonth(int $year, int $month): array
    {
        $rows = DB::run(
            self::PUBLIC_SELECT . "
             WHERE p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL
               AND YEAR(p.published_at) = ? AND MONTH(p.published_at) = ?
             ORDER BY p.`published_at` DESC",
            [$year, $month]
        )->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    /**
     * HTML-представление контента поста.
     *
     * Рендерит EditorJS-блоки из content_json через EditorJsRenderer.
     * Если JSON отсутствует, возвращает пустую строку.
     */
    public static function contentHtml(array $post): string
    {
        $raw = $post['content_json'] ?? '';

        if (is_string($raw) && trim($raw) !== '' && str_starts_with(ltrim($raw), '{')) {
            return (new \App\Services\EditorJsRenderer())->render($raw);
        }

        return '';
    }

    /**
     * Время чтения в минутах.
     *
     * Берёт готовое значение из колонки reading_minutes (заполняется при
     * сохранении). Если его нет (например, пост создан до миграции) — считает
     * из content_json фолбэком.
     */
    public static function readingMinutes(array $post): int
    {
        $stored = $post['reading_minutes'] ?? null;
        if ($stored !== null && $stored !== '') {
            return max(1, (int) $stored);
        }

        $text = self::plainText($post['content_json'] ?? '');

        if ($text === '') {
            return 1;
        }

        preg_match_all('/[\p{L}\p{N}]+/u', $text, $m);

        return max(1, (int) ceil(count($m[0]) / 180));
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
     */
    public static function cardExcerpt(array $post): string
    {
        $excerpt = trim((string) ($post['excerpt'] ?? ''));
        if ($excerpt !== '') {
            return $excerpt;
        }

        $text = trim(self::plainText((string) ($post['content_json'] ?? '')));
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
     * @param array<int, array> $posts
     * @return array<int, array>
     */
    public static function decorate(array $posts): array
    {
        if ($posts === []) {
            return $posts;
        }

        $ids = array_map(static fn (array $p): int => (int) $p['id'], $posts);
        $categories = Taxonomy::categoryForPosts($ids);

        foreach ($posts as &$post) {
            $post['reading'] = self::readingMinutes($post);
            $category = $categories[(int) $post['id']] ?? null;
            $post['category_name'] = $category['name'] ?? null;
            $post['category_slug'] = $category['slug'] ?? null;
            $post['cover_image'] = !empty($post['cover_path'])
                ? $post['cover_path']
                : self::firstContentImage($post['content_json'] ?? null);
            // Короткий анонс для карточек не затирает настоящий excerpt,
            // который выводится лидом на странице записи.
            $post['card_excerpt'] = self::cardExcerpt($post);
        }
        unset($post);

        return $posts;
    }

    /**
     * Похожие записи: сначала по общим категориям и тегам, затем —
     * последние опубликованные, если совпадений нет.
     *
     * @return array<int, array>
     */
    public static function related(int $postId, int $limit = 3): array
    {
        $rows = DB::run(
            "SELECT p.`id`, p.`slug`, p.`title`, p.`published_at`, p.`reading_minutes`,
                    COUNT(*) AS `shared`
             FROM `term_relationships` tr1
             JOIN `term_relationships` tr2
               ON tr2.`taxonomy_id` = tr1.`taxonomy_id` AND tr2.`post_id` <> tr1.`post_id`
             JOIN `posts` p ON p.`id` = tr2.`post_id`
             WHERE tr1.`post_id` = ?
               AND p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL
             GROUP BY p.`id`, p.`slug`, p.`title`, p.`published_at`, p.`reading_minutes`
             ORDER BY `shared` DESC, p.`published_at` DESC
             LIMIT ?",
            [$postId, $limit]
        )->fetchAll();

        if (is_array($rows) && $rows !== []) {
            return $rows;
        }

        $rows = DB::run(
            "SELECT p.`id`, p.`slug`, p.`title`, p.`published_at`, p.`reading_minutes`
             FROM `posts` p
             WHERE p.`type` = 'post' AND p.`status` = 'published'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL AND p.`id` <> ?
             ORDER BY p.`published_at` DESC
             LIMIT ?",
            [$postId, $limit]
        )->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    /**
     * Все посты (для админки) с фильтром по типу, отсортированные по дате.
     */
    public static function findAll(string $type = 'post', int $limit = 100, int $offset = 0): array
    {
        $rows = DB::run(
            "SELECT p.*, u.username AS author_name, m.`path` AS cover_path
             FROM `posts` p
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE p.`type` = ? AND p.`deleted_at` IS NULL
             ORDER BY p.`created_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [$type, $limit, $offset]
        )->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    /**
     * Ближайшие отложенные публикации (по дате), для блока на дашборде.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function scheduledUpcoming(int $days = 7, int $limit = 10): array
    {
        $days = max(1, min(60, $days));
        $limit = max(1, min(50, $limit));

        /** @var array<int, array<string, mixed>> $rows */
        $rows = DB::run(
            "SELECT `id`, `type`, `title`, `slug`, `published_at`
             FROM `posts`
             WHERE `status` = 'published' AND `deleted_at` IS NULL
               AND `published_at` IS NOT NULL AND `published_at` > NOW()
               AND `published_at` <= DATE_ADD(NOW(), INTERVAL " . $days . " DAY)
             ORDER BY `published_at` ASC
             LIMIT " . $limit
        )->fetchAll();

        return $rows;
    }
    /**
     * Короткий список записей и страниц для выпадающих списков в админке.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function titlesForSelect(int $limit = 100): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = DB::run(
            "SELECT `id`, `title`, `type`, `status`
             FROM `posts`
             WHERE `deleted_at` IS NULL
             ORDER BY `updated_at` DESC, `id` DESC
             LIMIT " . max(1, min(300, $limit))
        )->fetchAll();

        return $rows;
    }

    /**
     * Список постов для админки с поиском и фильтром по статусу.
     *
     * @return array<int, array>
     */
    public static function adminList(string $query = '', string $status = 'all', int $limit = 50, int $offset = 0): array
    {
        [$where, $params] = self::adminWhere($query, $status);

        $rows = DB::run(
            "SELECT p.*, u.username AS author_name, m.`path` AS cover_path
             FROM `posts` p
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             $where
             ORDER BY p.`created_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            array_merge($params, [$limit, $offset])
        )->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    public static function countAdmin(string $query = '', string $status = 'all'): int
    {
        [$where, $params] = self::adminWhere($query, $status);

        return (int) DB::run("SELECT COUNT(*) FROM `posts` p $where", $params)->fetchColumn();
    }

    /** Счётчики по статусам — для вкладок списка. */
    public static function adminCounts(): array
    {
        $row = DB::run(
            "SELECT COUNT(*) AS `all`,
                    COALESCE(SUM(`status` = 'draft'), 0) AS `draft`,
                    COALESCE(SUM(`status` = 'published' AND (`published_at` IS NULL OR `published_at` <= NOW())), 0) AS `published`,
                    COALESCE(SUM(`status` = 'published' AND `published_at` > NOW()), 0) AS `scheduled`
             FROM `posts`
             WHERE `type` = 'post' AND `deleted_at` IS NULL"
        )->fetch();

        return [
            'all' => (int) ($row['all'] ?? 0),
            'published' => (int) ($row['published'] ?? 0),
            'scheduled' => (int) ($row['scheduled'] ?? 0),
            'draft' => (int) ($row['draft'] ?? 0),
        ];
    }

    /** Массовая смена статуса. Возвращает число изменённых записей. */
    public static function setStatusMany(array $ids, string $status): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === [] || !in_array($status, ['draft', 'published'], true)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge([$status], $ids);

        $sql = "UPDATE `posts` SET `status` = ?, `updated_at` = NOW()";
        if ($status === 'published') {
            $sql .= ", `published_at` = IFNULL(`published_at`, NOW())";
        }
        $sql .= " WHERE `id` IN ($placeholders) AND `deleted_at` IS NULL";

        DB::run($sql, $params);

        return count($ids);
    }

    /** @return array{0:string,1:array} */
    private static function adminWhere(string $query, string $status): array
    {
        $where = "WHERE p.`type` = 'post' AND p.`deleted_at` IS NULL";
        $params = [];

        if ($status === 'scheduled') {
            $where .= ' AND p.`status` = ? AND p.`published_at` IS NOT NULL AND p.`published_at` > NOW()';
            $params[] = 'published';
        } elseif ($status === 'published') {
            $where .= ' AND p.`status` = ? AND (p.`published_at` IS NULL OR p.`published_at` <= NOW())';
            $params[] = 'published';
        } elseif ($status === 'draft') {
            $where .= ' AND p.`status` = ?';
            $params[] = 'draft';
        }

        $query = trim($query);
        if ($query !== '') {
            $like = '%' . $query . '%';
            $where .= ' AND (p.`title` LIKE ? OR p.`excerpt` LIKE ? OR p.`slug` LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        return [$where, $params];
    }

    /** Применить поля из истории версий (без слаг/категорий/обложки). */
    public static function applyRevision(int $postId, array $revision): void
    {
        $title = $revision['title'] ?? '';
        $contentJson = $revision['content_json'] ?? null;

        DB::run(
            "UPDATE `posts`
             SET `title` = ?, `excerpt` = ?, `content_json` = ?,
                 `search_text` = ?, `reading_minutes` = ?, `seo_title` = ?, `seo_description` = ?, `updated_at` = NOW()
             WHERE `id` = ?",
            [
                $title,
                $revision['excerpt'] ?? null,
                $contentJson,
                self::searchableText((string) $title, $contentJson),
                self::readingForContent($contentJson),
                $revision['seo_title'] ?? null,
                $revision['seo_description'] ?? null,
                $postId,
            ]
        );
    }

    /** Записи для sitemap: адрес и дата изменения.
     *
     * @return array<int, array{slug:string,updated_at:?string,published_at:?string}>
     */
    public static function sitemapEntries(): array
    {
        $rows = DB::run(
            "SELECT `slug`, `updated_at`, `published_at` FROM `posts`
             WHERE `type` = 'post' AND `status` = 'published'
               AND `published_at` IS NOT NULL AND `published_at` <= NOW()
               AND `deleted_at` IS NULL
             UNION ALL
             SELECT `slug`, `updated_at`, `published_at` FROM `posts`
             WHERE `type` = 'page' AND `status` = 'published'
               AND `in_sitemap` = 1 AND `deleted_at` IS NULL
             ORDER BY `published_at` DESC"
        )->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    /**
     * Секретный токен превью черновика.
     *
     * Постоянный для пары (пост, ключ сайта): ссылку можно сохранить
     * и отправить на вычитку, она не меняется от запроса к запросу.
     */
    public static function previewToken(int $id): string
    {
        return substr(hash_hmac('sha256', 'preview:' . $id, SigningKey::get()), 0, 32);
    }

    /**
     * Публичные страницы для админки.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function pages(): array
    {
        $rows = DB::run(
            "SELECT `id`, `title`, `slug`, `status`, `in_sitemap`, `updated_at`, `published_at`
             FROM `posts`
             WHERE `type` = 'page' AND `deleted_at` IS NULL
             ORDER BY `updated_at` DESC"
        )->fetchAll();

        return (array) $rows;
    }
    /** Пост для редактирования в админке (включая неопубликованные). */
    public static function findForEdit(int $id): ?array    {
        $row = DB::run(
            "SELECT p.*, m.`path` AS cover_path
             FROM `posts` p
             LEFT JOIN `media` m ON m.`id` = p.`cover_id`
             WHERE p.`id` = ? AND p.`deleted_at` IS NULL LIMIT 1",
            [$id]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Занят ли slug (исключая заданный id).
     *
     * Посты в корзине тоже учитываются: индекс `slug` в таблице уникальный,
     * и «свободный» по проверке slug уронил бы вставку на дубликате.
     */
    public static function slugExists(string $slug, ?int $excludeId = null): bool
    {
        $row = $excludeId !== null
            ? DB::run(
                "SELECT `id` FROM `posts` WHERE `slug` = ? AND `id` <> ? LIMIT 1",
                [$slug, $excludeId]
            )->fetch()
            : DB::run(
                "SELECT `id` FROM `posts` WHERE `slug` = ? LIMIT 1",
                [$slug]
            )->fetch();

        return is_array($row) && $row !== [];
    }

    /**
     * Свободный и допустимый slug записи.
     *
     * Транслитерирует источник, обходит системные пути и подбирает читаемый
     * суффикс вместо случайного, чтобы адрес оставался предсказуемым.
     */
    public static function uniqueSlug(string $source, ?int $excludeId = null): string
    {
        $base = self::makeSlug($source);

        if (in_array($base, self::RESERVED_SLUGS, true)) {
            $base .= '-1';
        }

        $candidate = $base;
        $suffix = 1;

        while (self::slugExists($candidate, $excludeId)) {
            $suffix++;
            if ($suffix > 50) {
                return $base . '-' . bin2hex(random_bytes(2));
            }
            $candidate = $base . '-' . $suffix;
        }

        return $candidate;
    }

    /**
     * Создать пост. Возвращает id.
     *
     * @param array $data ключи: type, status, title, slug, excerpt,
     *                   content_json, author_id, published_at, seo_title, seo_description
     */
    public static function createPost(array $data): int
    {
        $title = $data['title'] ?? '';
        $contentJson = $data['content_json'] ?? null;

        DB::run(
            "INSERT INTO `posts`
             (`type`, `status`, `title`, `slug`, `excerpt`, `content_json`, `search_text`, `reading_minutes`,
              `cover_id`, `author_id`, `seo_title`, `seo_description`, `in_sitemap`, `published_at`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())",
            [
                $data['type'] ?? 'post',
                $data['status'] ?? 'draft',
                $title,
                $data['slug'] ?? '',
                $data['excerpt'] ?? null,
                $contentJson,
                self::searchableText((string) $title, $contentJson),
                self::readingForContent($contentJson),
                $data['cover_id'] ?? null,
                $data['author_id'] ?? null,
                $data['seo_title'] ?? null,
                $data['seo_description'] ?? null,
                (int) ($data['in_sitemap'] ?? 1),
                $data['published_at'] ?? null,
            ]
        );

        return (int) DB::getPdoInstance()->lastInsertId();
    }

    /** Обновить пост. */
    public static function updatePost(int $id, array $data): void
    {
        $title = $data['title'] ?? '';
        $contentJson = $data['content_json'] ?? null;

        DB::run(
            "UPDATE `posts` SET
                `type` = ?, `status` = ?, `title` = ?, `slug` = ?, `excerpt` = ?,
                `content_json` = ?, `search_text` = ?, `reading_minutes` = ?, `cover_id` = ?, `seo_title` = ?, `seo_description` = ?, `in_sitemap` = ?,
                `published_at` = ?, `updated_at` = NOW()
             WHERE `id` = ?",
            [
                $data['type'] ?? 'post',
                $data['status'] ?? 'draft',
                $title,
                $data['slug'] ?? '',
                $data['excerpt'] ?? null,
                $contentJson,
                self::searchableText((string) $title, $contentJson),
                self::readingForContent($contentJson),
                $data['cover_id'] ?? null,
                $data['seo_title'] ?? null,
                $data['seo_description'] ?? null,
                (int) ($data['in_sitemap'] ?? 1),
                $data['published_at'] ?? null,
                $id,
            ]
        );
    }

    /** Мягкое удаление поста. */
    public static function softDelete(int $id): void
    {
        DB::run(
            "UPDATE `posts` SET `deleted_at` = NOW(), `updated_at` = NOW() WHERE `id` = ?",
            [$id]
        );
    }

    /** Посты в корзине (мягко удалённые). */
    public static function trashed(int $limit = 100, int $offset = 0): array
    {
        $rows = DB::run(
            "SELECT p.*, u.username AS author_name
             FROM `posts` p
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             WHERE p.`deleted_at` IS NOT NULL
             ORDER BY p.`deleted_at` DESC
             LIMIT ? OFFSET ?",
            [$limit, $offset]
        )->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    public static function countTrashed(): int
    {
        return (int) DB::run("SELECT COUNT(*) FROM `posts` WHERE `deleted_at` IS NOT NULL")->fetchColumn();
    }

    /** Восстановить пост из корзины. */
    public static function restore(int $id): void
    {
        DB::run(
            "UPDATE `posts` SET `deleted_at` = NULL, `updated_at` = NOW() WHERE `id` = ? AND `deleted_at` IS NOT NULL",
            [$id]
        );
    }

    /** Окончательно удалить пост и связанные данные. */
    public static function forceDelete(int $id): void
    {
        DB::run("DELETE FROM `comments` WHERE `post_id` = ?", [$id]);
        DB::run("DELETE FROM `term_relationships` WHERE `post_id` = ?", [$id]);
        foreach (['post_revisions'] as $table) {
            try {
                DB::run("DELETE FROM `$table` WHERE `post_id` = ?", [$id]);
            } catch (\Throwable) {
                // таблицы может не быть — не критично
            }
        }
        DB::run("DELETE FROM `posts` WHERE `id` = ?", [$id]);
    }

    /** Транслитерация в человекочитаемый slug. */
    public static function makeSlug(string $text): string
    {
        $map = ['а' => 'a','б' => 'b','в' => 'v','г' => 'g','д' => 'd','е' => 'e','ё' => 'e','ж' => 'zh','з' => 'z',
            'и' => 'i','й' => 'y','к' => 'k','л' => 'l','м' => 'm','н' => 'n','о' => 'o','п' => 'p','р' => 'r',
            'с' => 's','т' => 't','у' => 'u','ф' => 'f','х' => 'h','ц' => 'c','ч' => 'ch','ш' => 'sh','щ' => 'sch',
            'ъ' => '', 'ы' => 'y','ь' => '', 'э' => 'e','ю' => 'yu','я' => 'ya',' ' => '-', '_' => '-'];
        $text = mb_strtolower(trim($text));
        $out = strtr($text, $map);
        $out = preg_replace('/[^a-z0-9\-]/u', '', $out);
        $out = preg_replace('/-{2,}/', '-', $out);
        // Ограничение длины под колонку slug (varchar 191).
        $out = mb_substr(trim($out, '-'), 0, 180);

        return $out === '' ? 'post-' . bin2hex(random_bytes(4)) : $out;
    }
}