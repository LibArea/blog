<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;
use App\Services\Security\SigningKey;

/**
 * Записи: создание, изменение, удаление, адреса и токены.
 *
 * Выборки — EntryQuery (публичные) и EntryAdminQuery (админка),
 * текстовые представления — EntryContent.
 */
final class Entry
{
    /**
     * Пути, занятые маршрутами приложения. Пост в корне (`/{slug}`) не может
     * занимать их: иначе он недоступен, а сайт отдаёт чужую страницу.
     */
    private const RESERVED_SLUGS = [
        'admin', 'login', 'logout', 'register', 'account', 'forgot', 'reset',
        'search', 'archive', 'categories', 'category', 'tag', 'author', 'comment',
        'reactions', 'contact', 'subscribe', 'questions', 'notifications',
        'verify-email', 'feed', 'robots', 'sitemap', 'maintenance', 'lang',
        'preview', 'install', 'assets', 'uploads', 'hlresource', 'index',
        'healthz', 'webmention', 'cron', 'theme-asset', 'theme', 'media', 'api',
        'plugin', 'publish', 'series', 'access',
    ];

    /** @var list<string>|null кэш занятых корневых адресов на запрос */
    private static ?array $reservedSlugsCache = null;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Занятые корневые адреса: статические пути ядра и префиксы маршрутов
     * установленных плагинов (их читаем из манифестов, чтобы новый плагин
     * не оставил статью недоступной).
     *
     * @return list<string>
     */
    private static function reservedSlugs(): array
    {
        if (self::$reservedSlugsCache !== null) {
            return self::$reservedSlugsCache;
        }

        $reserved = array_merge(self::RESERVED_SLUGS, \App\Services\I18n\Locales::supported());
        $root = dirname(__DIR__, 2);

        foreach (glob($root . '/plugins/*/plugin.json') ?: [] as $manifestFile) {
            $raw = (string) @file_get_contents($manifestFile);
            if (str_starts_with($raw, "\xEF\xBB\xBF")) {
                $raw = substr($raw, 3);
            }
            $data = json_decode($raw, true);
            if (!is_array($data) || !isset($data['routes'])) {
                continue;
            }

            $routes = $data['routes'];
            if (is_array($routes) && !array_is_list($routes)) {
                $routes = [$routes];
            }
            if (!is_array($routes)) {
                continue;
            }

            foreach ($routes as $route) {
                if (!is_array($route)) {
                    continue;
                }
                $prefix = trim((string) ($route['prefix'] ?? ''), '/');
                if ($prefix !== '' && !str_contains($prefix, '/')) {
                    $reserved[] = strtolower($prefix);
                }
            }
        }

        return self::$reservedSlugsCache = array_values(array_unique($reserved));
    }

    /** Сбросить кэш занятых адресов (тесты, смена набора плагинов). */
    public static function forgetReservedSlugs(): void
    {
        self::$reservedSlugsCache = null;
    }

    /**
     * Массовая смена статуса. Возвращает число изменённых записей.
     *
     * @param array<int> $ids
     */
    public function setStatusMany(array $ids, string $status): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === [] || !in_array($status, ['draft', 'published'], true)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge([$status], $ids);

        $sql = "UPDATE `entries` SET `status` = ?, `updated_at` = NOW(), `version` = `version` + 1";
        if ($status === 'published') {
            $sql .= ", `published_at` = IFNULL(`published_at`, NOW())";
        }
        $sql .= " WHERE `id` IN ($placeholders) AND `deleted_at` IS NULL";

        $this->db->run($sql, $params);

        return count($ids);
    }

    /**
     * Одобрить или отклонить одну запись из очереди модерации.
     *
     * Изменение атомарное: строка должна всё ещё быть в статусе pending и
     * иметь ожидаемую версию, иначе запись уже изменилась в другой вкладке.
     */
    public function moderate(int $id, string $status, int $expectedVersion): bool
    {
        if ($id <= 0 || $expectedVersion <= 0 || !in_array($status, ['draft', 'published'], true)) {
            return false;
        }

        $statement = $this->db->run(
            "UPDATE `entries`
             SET `status` = ?, `updated_at` = NOW(), `version` = `version` + 1,
                 `published_at` = IF(? = 'published', IFNULL(`published_at`, NOW()), `published_at`)
             WHERE `id` = ? AND `status` = 'pending' AND `version` = ? AND `deleted_at` IS NULL",
            [$status, $status, $id, $expectedVersion]
        );

        return $statement->rowCount() === 1;
    }

    /**
     * Применить поля из истории версий (без слаг/категорий/обложки).
     *
     * @param array<string, mixed> $revision
     */
    public function applyRevision(int $postId, array $revision, ?int $expectedVersion = null): bool
    {
        $title = $revision['title'] ?? '';
        $contentJson = $revision['content_json'] ?? null;

        $sql = "UPDATE `entries`
             SET `title` = ?, `excerpt` = ?, `content_json` = ?,
                 `search_text` = ?, `reading_minutes` = ?, `seo_title` = ?, `seo_description` = ?,
                 `updated_at` = NOW(), `version` = `version` + 1
             WHERE `id` = ?";
        $params = [
            $title,
            $revision['excerpt'] ?? null,
            $contentJson,
            EntryContent::searchableText((string) $title, $contentJson),
            EntryContent::readingForContent($contentJson),
            $revision['seo_title'] ?? null,
            $revision['seo_description'] ?? null,
            $postId,
        ];

        if ($expectedVersion !== null) {
            $sql .= ' AND `version` = ?';
            $params[] = $expectedVersion;
        }

        $statement = $this->db->run($sql, $params);

        return $expectedVersion === null || $statement->rowCount() > 0;
    }

    /**
     * Секретный токен превью черновика.
     *
     * Постоянный для пары (пост, ключ сайта): ссылку можно сохранить
     * и отправить на вычитку, она не меняется от запроса к запросу.
     * После Entry::rotatePreviewToken() номер версии входит в подпись,
     * и прежние ссылки перестают действовать. Для версии 0 формула прежняя.
     */
    public function previewToken(int $id): string
    {
        $version = $this->previewVersion($id);
        $payload = $version > 0 ? 'preview:' . $id . ':' . $version : 'preview:' . $id;

        return substr(hash_hmac('sha256', $payload, SigningKey::get()), 0, 32);
    }

    /** Готовая ссылка предпросмотра черновика /preview/{id}/{token}. */
    public function previewUrl(int $id): string
    {
        return route('preview', ['id' => $id, 'token' => $this->previewToken($id)]);
    }

    /** Сменить секретную ссылку предпросмотра: прежний токен перестанет работать. */
    public function rotatePreviewToken(int $id): void
    {
        if ($id > 0) {
            $this->db->run('UPDATE `entries` SET `preview_version` = `preview_version` + 1 WHERE `id` = ?', [$id]);
        }
    }

    /** Номер версии ссылки предпросмотра (0, если колонка ещё не мигрирована). */
    private function previewVersion(int $id): int
    {
        try {
            $value = $this->db->run('SELECT `preview_version` FROM `entries` WHERE `id` = ? LIMIT 1', [$id])->fetchColumn();

            return $value === false ? 0 : (int) $value;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Занят ли slug в указанном языке (исключая заданный id).
     *
     * Посты в корзине тоже учитываются: уникальный индекс `locale, slug`
     * не даст вставить дубликат. Одинаковый slug в другом языке разрешён.
     */
    public function slugExists(string $slug, ?int $excludeId = null, ?string $locale = null): bool
    {
        $locale = \App\Services\I18n\Locales::canonical((string) ($locale ?? ''))
            ?? \App\Services\I18n\ContentI18n::defaultLocale();

        $row = $excludeId !== null
            ? $this->db->run(
                "SELECT `id` FROM `entries` WHERE `slug` = ? AND `locale` = ? AND `id` <> ? LIMIT 1",
                [$slug, $locale, $excludeId]
            )->fetch()
            : $this->db->run(
                "SELECT `id` FROM `entries` WHERE `slug` = ? AND `locale` = ? LIMIT 1",
                [$slug, $locale]
            )->fetch();

        if (is_array($row) && $row !== []) {
            return true;
        }

        // Старый адрес другой записи тоже не занимаем: по нему стоит 301.
        // Свой прежний адрес владелец может вернуть.
        return (new EntrySlug($this->db))->exists($slug, $excludeId, $locale);
    }

    /**
     * Свободный и допустимый slug записи в указанном языке.
     *
     * Транслитерирует источник, обходит системные пути и подбирает читаемый
     * суффикс вместо случайного, чтобы адрес оставался предсказуемым.
     */
    public function uniqueSlug(string $source, ?int $excludeId = null, ?string $locale = null): string
    {
        $base = self::makeSlug($source);

        if (in_array(strtolower($base), self::reservedSlugs(), true)) {
            $base .= '-1';
        }

        $candidate = $base;
        $suffix = 1;

        while ($this->slugExists($candidate, $excludeId, $locale)) {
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
     * @param array<string, mixed> $data ключи: type, status, title, slug, excerpt,
     *                   content_json, author_id, published_at, seo_title, seo_description
     */
    public function createPost(array $data): int
    {
        $title = $data['title'] ?? '';
        $contentJson = $data['content_json'] ?? null;
        $status = (string) ($data['status'] ?? 'draft');
        $locale = \App\Services\I18n\Locales::canonical((string) ($data['locale'] ?? ''))
            ?? \App\Services\I18n\ContentI18n::defaultLocale();
        $group = trim((string) ($data['translation_group'] ?? ''));
        if ($group === '') {
            $group = self::newTranslationGroup();
        }

        $this->db->run(
            "INSERT INTO `entries`
             (`type`, `locale`, `translation_group`, `status`, `visibility`, `password_hash`, `price`, `currency`, `title`, `slug`, `excerpt`, `content_json`, `search_text`, `reading_minutes`,
              `cover_id`, `author_id`, `seo_title`, `seo_description`, `in_sitemap`, `is_pinned`, `comments_closed`, `published_at`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(?, IF(? = 'published', NOW(), NULL)), NOW(), NOW())",
            [
                $data['type'] ?? 'post',
                $locale,
                $group,
                $status,
                \App\Services\Content\EntryAccess::normalizeVisibility((string) ($data['visibility'] ?? \App\Services\Content\EntryAccess::PUBLIC)),
                $data['password_hash'] ?? null,
                max(0, (int) ($data['price'] ?? 0)),
                \App\Services\Content\EntryAccess::normalizeCurrency((string) ($data['currency'] ?? 'RUB')),
                $title,
                $data['slug'] ?? '',
                $data['excerpt'] ?? null,
                $contentJson,
                EntryContent::searchableText((string) $title, $contentJson),
                EntryContent::readingForContent($contentJson),
                $data['cover_id'] ?? null,
                $data['author_id'] ?? null,
                $data['seo_title'] ?? null,
                $data['seo_description'] ?? null,
                (int) ($data['in_sitemap'] ?? 1),
                (int) ($data['is_pinned'] ?? 0),
                (int) ($data['comments_closed'] ?? 0),
                $data['published_at'] ?? null,
                $status,
            ]
        );

        return $this->db->lastId();
    }

    /** Новая группа переводов: общий идентификатор равноправных версий. */
    public static function newTranslationGroup(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Назначить группу перевода существующей записи, если её ещё нет. */
    public function ensureTranslationGroup(int $id): string
    {
        $current = $this->db->run('SELECT `translation_group` FROM `entries` WHERE `id` = ? LIMIT 1', [$id])->fetchColumn();
        if (is_string($current) && $current !== '') {
            return $current;
        }

        $group = self::newTranslationGroup();
        $this->db->run('UPDATE `entries` SET `translation_group` = ? WHERE `id` = ?', [$group, $id]);

        return $group;
    }

    /**
     * Обновить запись. При переданной $expectedVersion сохранение проходит,
     * только если в базе всё ещё эта версия (защита от перезаписи из другой вкладки).
     *
     * @param array<string, mixed> $data
     */
    public function updatePost(int $id, array $data, ?int $expectedVersion = null): bool
    {
        $title = $data['title'] ?? '';
        $contentJson = $data['content_json'] ?? null;
        $status = (string) ($data['status'] ?? 'draft');

        $locale = isset($data['locale'])
            ? (\App\Services\I18n\Locales::canonical((string) $data['locale']) ?? null)
            : null;
        $group = isset($data['translation_group']) && trim((string) $data['translation_group']) !== ''
            ? trim((string) $data['translation_group'])
            : null;

        $sql = "UPDATE `entries` SET
                `type` = ?, `locale` = COALESCE(?, `locale`), `translation_group` = COALESCE(?, `translation_group`),
                `status` = ?, `visibility` = COALESCE(?, `visibility`),
                `password_hash` = IF(?, ?, `password_hash`),
                `price` = COALESCE(?, `price`), `currency` = COALESCE(?, `currency`),
                `title` = ?, `slug` = ?, `excerpt` = ?,
                `content_json` = ?, `search_text` = ?, `reading_minutes` = ?, `cover_id` = ?, `seo_title` = ?, `seo_description` = ?, `in_sitemap` = ?, `is_pinned` = ?, `comments_closed` = ?,
                `published_at` = CASE WHEN ? = 1 THEN NOW()
                    ELSE COALESCE(?, IF(? = 'published', COALESCE(`published_at`, NOW()), NULL)) END, `updated_at` = NOW(),
                `version` = `version` + 1
             WHERE `id` = ?";

        $params = [
            $data['type'] ?? 'post',
            $locale,
            $group,
            $status,
            isset($data['visibility']) ? \App\Services\Content\EntryAccess::normalizeVisibility((string) $data['visibility']) : null,
            array_key_exists('password_hash', $data) ? 1 : 0,
            $data['password_hash'] ?? null,
            isset($data['price']) ? max(0, (int) $data['price']) : null,
            isset($data['currency']) ? \App\Services\Content\EntryAccess::normalizeCurrency((string) $data['currency']) : null,
            $title,
            $data['slug'] ?? '',
            $data['excerpt'] ?? null,
            $contentJson,
            EntryContent::searchableText((string) $title, $contentJson),
            EntryContent::readingForContent($contentJson),
            $data['cover_id'] ?? null,
            $data['seo_title'] ?? null,
            $data['seo_description'] ?? null,
            (int) ($data['in_sitemap'] ?? 1),
            (int) ($data['is_pinned'] ?? 0),
            (int) ($data['comments_closed'] ?? 0),
            !empty($data['publish_now']) ? 1 : 0,
            $data['published_at'] ?? null,
            $status,
            $id,
        ];

        if ($expectedVersion !== null) {
            $sql .= ' AND `version` = ?';
            $params[] = $expectedVersion;
        }

        $statement = $this->db->run($sql, $params);

        return $expectedVersion === null || $statement->rowCount() > 0;
    }

    /** Мягкое удаление поста. Возвращает true, если запись действительно изменена. */
    public function softDelete(int $id): bool
    {
        $statement = $this->db->run(
            "UPDATE `entries` SET `deleted_at` = NOW(), `updated_at` = NOW(), `version` = `version` + 1
             WHERE `id` = ? AND `deleted_at` IS NULL",
            [$id]
        );

        return $statement->rowCount() > 0;
    }

    /** Восстановить пост из корзины. */
    public function restore(int $id): void
    {
        $this->db->run(
            "UPDATE `entries` SET `deleted_at` = NULL, `updated_at` = NOW(), `version` = `version` + 1
             WHERE `id` = ? AND `deleted_at` IS NOT NULL",
            [$id]
        );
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
        $out = preg_replace('/[^a-z0-9\-]/u', '', $out) ?? '';
        $out = preg_replace('/-{2,}/', '-', $out) ?? '';
        // Ограничение длины под колонку slug (varchar 191).
        $out = mb_substr(trim($out, '-'), 0, 180);

        return $out === '' ? 'post-' . bin2hex(random_bytes(4)) : $out;
    }

    /**
     * Явный список полей записи для экспорта контента.
     *
     * Пароль записи (password_hash) и производный search_text не выгружаются:
     * хеш пароля — секрет, а поисковый текст пересчитывается при импорте.
     */
    public const EXPORT_COLUMNS = '`id`, `type`, `locale`, `translation_group`, `status`, `visibility`, `price`, `currency`,
        `title`, `slug`, `excerpt`, `content_json`, `cover_id`, `author_id`, `seo_title`, `seo_description`,
        `in_sitemap`, `is_pinned`, `comments_closed`, `published_at`, `created_at`, `updated_at`, `deleted_at`,
        `reading_minutes`, `views`, `version`';

    /**
     * Все записи и страницы в исходном порядке — для экспорта контента.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allForExport(): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run('SELECT ' . self::EXPORT_COLUMNS . ' FROM `entries` ORDER BY `id` ASC')->fetchAll();

        return $rows;
    }

    /**
     * Создать запись при импорте (даты, видимость и deleted_at из архива). Возвращает id.
     *
     * @param array<string, mixed> $data
     */
    /** Сырой content_json для второго прохода импорта ссылок. */
    public function importContentJson(int $id): ?string
    {
        $value = $this->db->run('SELECT `content_json` FROM `entries` WHERE `id` = ? LIMIT 1', [$id])->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /** Пересчитать производные поля после переписывания ссылок импорта. */
    public function importUpdateContent(int $id, ?string $contentJson): void
    {
        $title = $this->db->run('SELECT `title` FROM `entries` WHERE `id` = ? LIMIT 1', [$id])->fetchColumn();
        if ($title === false) {
            return;
        }

        $this->db->run(
            'UPDATE `entries` SET `content_json` = ?, `search_text` = ?, `reading_minutes` = ? WHERE `id` = ?',
            [
                $contentJson,
                EntryContent::searchableText((string) $title, $contentJson),
                EntryContent::readingForContent($contentJson),
                $id,
            ]
        );
    }

    /**
     * Создать запись при импорте (даты, видимость и deleted_at из архива). Возвращает id.
     *
     * @param array<string, mixed> $data
     */
    public function importCreate(array $data): int
    {
        $locale = \App\Services\I18n\Locales::canonical((string) ($data['locale'] ?? ''))
            ?? \App\Services\I18n\ContentI18n::defaultLocale();
        $group = trim((string) ($data['translation_group'] ?? ''));
        if ($group === '') {
            $group = null;
        }

        $this->db->run(
            "INSERT INTO `entries`
             (`type`, `locale`, `translation_group`, `status`, `visibility`, `price`, `currency`, `title`, `slug`, `excerpt`,
              `content_json`, `search_text`, `reading_minutes`, `cover_id`, `author_id`, `seo_title`, `seo_description`,
              `in_sitemap`, `is_pinned`, `comments_closed`, `published_at`, `created_at`, `updated_at`, `deleted_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $data['type'] ?? 'post',
                $locale,
                $group,
                $data['status'] ?? 'draft',
                \App\Services\Content\EntryAccess::normalizeVisibility((string) ($data['visibility'] ?? \App\Services\Content\EntryAccess::PUBLIC)),
                max(0, (int) ($data['price'] ?? 0)),
                \App\Services\Content\EntryAccess::normalizeCurrency((string) ($data['currency'] ?? 'RUB')),
                $data['title'],
                $data['slug'],
                $data['excerpt'] ?? '',
                $data['content_json'] ?? null,
                EntryContent::searchableText((string) ($data['title'] ?? ''), $data['content_json'] ?? null),
                EntryContent::readingForContent($data['content_json'] ?? null),
                $data['cover_id'] ?? null,
                $data['author_id'] ?? null,
                $data['seo_title'] ?? null,
                $data['seo_description'] ?? null,
                (int) ($data['in_sitemap'] ?? 1),
                (int) ($data['is_pinned'] ?? 0),
                (int) ($data['comments_closed'] ?? 0),
                $data['published_at'] ?? null,
                $data['created_at'] ?? date('Y-m-d H:i:s'),
                $data['updated_at'] ?? date('Y-m-d H:i:s'),
                $data['deleted_at'] ?? null,
            ]
        );

        return $this->db->lastId();
    }
}
