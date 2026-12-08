<?php

declare(strict_types=1);

namespace App\Models;

use Hleb\Base\Model;
use Hleb\Static\DB;
use App\Services\Security\SigningKey;

/**
 * Записи: создание, изменение, удаление, адреса и токены.
 *
 * Выборки — PostQuery (публичные) и PostAdminQuery (админка),
 * текстовые представления — PostContent.
 */
final class Post extends Model
{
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
                PostContent::searchableText((string) $title, $contentJson),
                PostContent::readingForContent($contentJson),
                $revision['seo_title'] ?? null,
                $revision['seo_description'] ?? null,
                $postId,
            ]
        );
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
              `cover_id`, `author_id`, `seo_title`, `seo_description`, `in_sitemap`, `is_pinned`, `comments_closed`, `published_at`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())",
            [
                $data['type'] ?? 'post',
                $data['status'] ?? 'draft',
                $title,
                $data['slug'] ?? '',
                $data['excerpt'] ?? null,
                $contentJson,
                PostContent::searchableText((string) $title, $contentJson),
                PostContent::readingForContent($contentJson),
                $data['cover_id'] ?? null,
                $data['author_id'] ?? null,
                $data['seo_title'] ?? null,
                $data['seo_description'] ?? null,
                (int) ($data['in_sitemap'] ?? 1),
                (int) ($data['is_pinned'] ?? 0),
                (int) ($data['comments_closed'] ?? 0),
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
                `content_json` = ?, `search_text` = ?, `reading_minutes` = ?, `cover_id` = ?, `seo_title` = ?, `seo_description` = ?, `in_sitemap` = ?, `is_pinned` = ?, `comments_closed` = ?,
                `published_at` = ?, `updated_at` = NOW()
             WHERE `id` = ?",
            [
                $data['type'] ?? 'post',
                $data['status'] ?? 'draft',
                $title,
                $data['slug'] ?? '',
                $data['excerpt'] ?? null,
                $contentJson,
                PostContent::searchableText((string) $title, $contentJson),
                PostContent::readingForContent($contentJson),
                $data['cover_id'] ?? null,
                $data['seo_title'] ?? null,
                $data['seo_description'] ?? null,
                (int) ($data['in_sitemap'] ?? 1),
                (int) ($data['is_pinned'] ?? 0),
                (int) ($data['comments_closed'] ?? 0),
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
        $commentIds = DB::run("SELECT `id` FROM `comments` WHERE `post_id` = ?", [$id])->fetchAll(\PDO::FETCH_COLUMN);
        if (is_array($commentIds) && $commentIds !== []) {
            Reaction::clearForMany('comment', array_map('intval', $commentIds));
        }
        Reaction::clearFor('post', $id);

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
