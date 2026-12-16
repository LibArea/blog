<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Models\Db;
use App\Models\Post;
use App\Models\PostContent;
use App\Models\PostMeta;
use App\Models\UserQuery;
use App\Models\User;
use App\Services\Content\PostTypes;
use App\Services\Security\Gate;
use App\Services\Security\RoleRegistry;
use PharData;
use RuntimeException;
use Throwable;

/**
 * Импорт архива, собранного ContentExport.
 *
 * Это перенос контента, а не восстановление сайта: пароли и секреты в экспорт
 * не попадают, поэтому пользователи создаются с недоступным паролем и должны
 * сбросить его через «Забыли пароль». Изображения импортируются только те,
 * чьи файлы уже лежат в public/uploads (их приносит бэкап).
 *
 * Импорт идёт в текущую базу и рассчитан на перенос в чистую установку или
 * добавление контента на другой сайт; повторный импорт создаст дубликаты
 * с суффиксом в слаге.
 */
final class ContentImport
{
    public const FORMAT = 'libarea-blog-export';

    public const MAX_BYTES = 64 * 1024 * 1024;

    public function __construct(private readonly string $root)
    {
    }

    /**
     * @param int $fallbackAuthor автор для записей, чьего автора не нашлось
     * @return array{ok:false,error:string}|array{
     *   ok:true,posts:int,pages:int,comments:int,users:int,terms:int,media:int,menu:int,skipped:int,warnings:list<string>
     * }
     */
    public function import(string $path, int $fallbackAuthor = 0, ?string $format = null, bool $preserveRoles = false): array
    {
        $data = $this->payload($path, $format);
        if (!isset($data['json'])) {
            return ['ok' => false, 'error' => (string) ($data['error'] ?? 'export.import_bad_file')];
        }

        $json = $data['json'];
        $warnings = [];

        $posts = is_array($json['posts'] ?? null) ? $json['posts'] : [];
        $terms = is_array($json['terms'] ?? null) ? $json['terms'] : [];
        $comments = is_array($json['comments'] ?? null) ? $json['comments'] : [];
        $users = is_array($json['users'] ?? null) ? $json['users'] : [];
        $media = is_array($json['media'] ?? null) ? $json['media'] : [];
        $menu = is_array($json['menu'] ?? null) ? $json['menu'] : [];
        $links = is_array($json['post_terms'] ?? null) ? $json['post_terms'] : [];
        $postMeta = is_array($json['post_meta'] ?? null) ? $json['post_meta'] : [];
        $postAuthors = is_array($json['post_authors'] ?? null) ? $json['post_authors'] : [];

        if ($posts === []) {
            return ['ok' => false, 'error' => 'export.import_empty'];
        }

        $skipped = 0;
        $userMap = [];
        $termMap = [];
        $postMap = [];
        $commentMap = [];

        try {
            Db::run('START TRANSACTION');

            // 1. Пользователи: существующих ищем по email, новых создаём без пароля.
            foreach ($users as $user) {
                $oldId = (int) ($user['id'] ?? 0);
                $email = trim((string) ($user['email'] ?? ''));
                if ($oldId <= 0 || $email === '') {
                    $skipped++;

                    continue;
                }

                $existing = Db::run('SELECT `id` FROM `users` WHERE `email` = ? LIMIT 1', [$email])->fetchColumn();
                if ($existing !== false) {
                    $userMap[$oldId] = (int) $existing;

                    continue;
                }

                $username = $this->uniqueUsername((string) ($user['username'] ?? 'user' . $oldId));
                // По умолчанию переносим авторство с минимальными правами; роли
                // из архива применяются лишь по явному выбору и в пределах прав актора.
                $sourceRole = (string) ($user['role'] ?? 'user');
                if ($preserveRoles) {
                    $role = $this->importedRole($sourceRole, $fallbackAuthor);
                    if ($role !== $sourceRole) {
                        $warnings[] = 'export.import_role_reduced';
                    }
                } else {
                    $role = 'user';
                }

                Db::run(
                    "INSERT INTO `users` (`username`, `email`, `password`, `role`, `is_active`,
                        `show_author_page`, `notify_replies`, `notify_activity`, `created_at`, `updated_at`)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())",
                    [
                        $username,
                        $email,
                        password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
                        $role,
                        (int) ($user['is_active'] ?? 1),
                        (int) ($user['show_author_page'] ?? 1),
                        (int) ($user['notify_replies'] ?? 1),
                        (int) ($user['notify_activity'] ?? 1),
                        (string) ($user['created_at'] ?? date('Y-m-d H:i:s')),
                    ]
                );

                $userMap[$oldId] = (int) Db::run('SELECT LAST_INSERT_ID()')->fetchColumn();
            }

            // 2. Медиа: только те записи, чьи файлы есть на диске.
            $mediaMap = [];
            $mediaCount = 0;
            foreach ($media as $item) {
                $path = trim((string) ($item['path'] ?? ''));
                // В базе путь хранится без ведущего слэша (uploads/...), а к public
                // его нужно приклеить как /uploads/... — иначе файл не находится.
                $file = $this->root . '/public/' . ltrim($path, '/');
                if ($path === '' || !is_file($file)) {
                    $skipped++;

                    continue;
                }

                // Тот же файл уже в медиатеке — переиспользуем запись,
                // иначе повторный импорт упирается в уникальность пути.
                $existingMedia = Db::run(
                    'SELECT `id` FROM `media` WHERE `path` = ? LIMIT 1',
                    [$path]
                )->fetchColumn();
                if ($existingMedia !== false) {
                    $mediaMap[(int) ($item['id'] ?? 0)] = (int) $existingMedia;

                    continue;
                }

                Db::run(
                    "INSERT INTO `media` (`disk`, `user_id`, `purpose`, `path`, `mime`, `width`, `height`, `bytes`, `alt`, `created_at`)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        (string) ($item['disk'] ?? 'local'),
                        $userMap[(int) ($item['user_id'] ?? 0)] ?? null,
                        (string) ($item['purpose'] ?? 'post'),
                        $path,
                        (string) ($item['mime'] ?? 'application/octet-stream'),
                        (int) ($item['width'] ?? 0),
                        (int) ($item['height'] ?? 0),
                        (int) ($item['bytes'] ?? 0),
                        (string) ($item['alt'] ?? ''),
                        (string) ($item['created_at'] ?? date('Y-m-d H:i:s')),
                    ]
                );

                $mediaMap[(int) ($item['id'] ?? 0)] = (int) Db::run('SELECT LAST_INSERT_ID()')->fetchColumn();
                $mediaCount++;
            }

            // 3. Термины: одноимённые категории и теги переиспользуем.
            $termCount = 0;
            foreach ($terms as $term) {
                $oldId = (int) ($term['id'] ?? 0);
                $taxonomy = (string) ($term['taxonomy'] ?? '');
                $slug = (string) ($term['slug'] ?? '');
                if ($oldId <= 0 || $slug === '' || !in_array($taxonomy, ['category', 'tag'], true)) {
                    $skipped++;

                    continue;
                }

                $existing = Db::run(
                    'SELECT `id` FROM `taxonomies` WHERE `taxonomy` = ? AND `slug` = ? LIMIT 1',
                    [$taxonomy, $slug]
                )->fetchColumn();

                if ($existing !== false) {
                    $termMap[$oldId] = (int) $existing;

                    continue;
                }

                Db::run(
                    "INSERT INTO `taxonomies` (`taxonomy`, `name`, `slug`, `description`, `seo_title`, `seo_description`, `created_at`)
                     VALUES (?, ?, ?, ?, ?, ?, NOW())",
                    [
                        $taxonomy,
                        (string) ($term['name'] ?? $slug),
                        $slug,
                        (string) ($term['description'] ?? ''),
                        $term['seo_title'] ?? null,
                        $term['seo_description'] ?? null,
                    ]
                );

                $termMap[$oldId] = (int) Db::run('SELECT LAST_INSERT_ID()')->fetchColumn();
                $termCount++;
            }

            // 4. Записи и страницы.
            $postsCount = 0;
            $pagesCount = 0;

            foreach ($posts as $post) {
                $oldId = (int) ($post['id'] ?? 0);
                if ($oldId <= 0) {
                    $skipped++;

                    continue;
                }

                // Тип переносим как есть; неизвестный пропускаем, а не превращаем в статью.
                $type = (string) ($post['type'] ?? 'post');
                if (!PostTypes::exists($type)) {
                    $skipped++;
                    $warnings[] = 'export.import_unknown_type';

                    continue;
                }

                $status = in_array(($post['status'] ?? 'draft'), ['draft', 'published', 'pending', 'trash'], true)
                    ? (string) $post['status']
                    : 'draft';

                $title = (string) ($post['title'] ?? '');
                $slug = $this->uniqueSlug((string) ($post['slug'] ?? ''), $title);
                $contentJson = $post['content_json'] ?? null;

                Db::run(
                    "INSERT INTO `posts`
                     (`type`, `status`, `title`, `slug`, `excerpt`, `content_json`, `search_text`, `reading_minutes`,
                      `cover_id`, `author_id`, `seo_title`, `seo_description`, `in_sitemap`, `is_pinned`,
                      `comments_closed`, `published_at`, `created_at`, `updated_at`, `deleted_at`)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $type,
                        $status,
                        $title,
                        $slug,
                        (string) ($post['excerpt'] ?? ''),
                        $contentJson,
                        PostContent::searchableText($title, is_string($contentJson) ? $contentJson : null),
                        PostContent::readingForContent(is_string($contentJson) ? $contentJson : null),
                        $mediaMap[(int) ($post['cover_id'] ?? 0)] ?? null,
                        $userMap[(int) ($post['author_id'] ?? 0)] ?? ($fallbackAuthor > 0 ? $fallbackAuthor : null),
                        $post['seo_title'] ?? null,
                        $post['seo_description'] ?? null,
                        (int) ($post['in_sitemap'] ?? 1),
                        (int) ($post['is_pinned'] ?? 0),
                        (int) ($post['comments_closed'] ?? 0),
                        $post['published_at'] ?? null,
                        (string) ($post['created_at'] ?? date('Y-m-d H:i:s')),
                        (string) ($post['updated_at'] ?? date('Y-m-d H:i:s')),
                        $post['deleted_at'] ?? null,
                    ]
                );

                $postMap[$oldId] = (int) Db::run('SELECT LAST_INSERT_ID()')->fetchColumn();

                if ($type === 'page') {
                    $pagesCount++;
                } else {
                    $postsCount++;
                }
            }

            // 4б. Метаданные и соавторы записей (пересчёт post_id и user_id).
            foreach ($postMeta as $meta) {
                $newPostId = $postMap[(int) ($meta['post_id'] ?? 0)] ?? 0;
                $key = trim((string) ($meta['meta_key'] ?? ''));
                if ($newPostId <= 0 || !PostMeta::isValidKey($key)) {
                    continue;
                }

                $raw = (string) ($meta['meta_value'] ?? '');
                $decoded = json_decode($raw, true);
                $value = ($decoded === null && trim($raw) !== 'null') ? $raw : $decoded;
                if ($value === null) {
                    continue;
                }

                try {
                    PostMeta::set($newPostId, $key, $value);
                } catch (Throwable) {
                    // Некорректное значение метаданных не должно срывать импорт.
                }
            }

            foreach ($postAuthors as $row) {
                $newPostId = $postMap[(int) ($row['post_id'] ?? 0)] ?? 0;
                $newUserId = $userMap[(int) ($row['user_id'] ?? 0)] ?? 0;
                if ($newPostId <= 0 || $newUserId <= 0) {
                    continue;
                }

                $role = trim((string) ($row['role'] ?? 'coauthor'));
                $role = mb_substr($role !== '' ? $role : 'coauthor', 0, 20);
                Db::run(
                    'INSERT IGNORE INTO `post_authors` (`post_id`, `user_id`, `role`) VALUES (?, ?, ?)',
                    [$newPostId, $newUserId, $role]
                );
            }

            // 5. Связи записей с категориями и тегами.
            foreach ($links as $oldPostId => $postTerms) {
                $newPostId = $postMap[(int) $oldPostId] ?? 0;
                if ($newPostId <= 0 || !is_array($postTerms)) {
                    continue;
                }

                foreach ($postTerms as $term) {
                    $taxonomy = (string) ($term['taxonomy'] ?? '');
                    $slug = (string) ($term['slug'] ?? '');
                    if ($taxonomy === '' || $slug === '') {
                        continue;
                    }

                    $termId = Db::run(
                        'SELECT `id` FROM `taxonomies` WHERE `taxonomy` = ? AND `slug` = ? LIMIT 1',
                        [$taxonomy, $slug]
                    )->fetchColumn();

                    if ($termId === false) {
                        continue;
                    }

                    Db::run(
                        'INSERT IGNORE INTO `term_relationships` (`post_id`, `taxonomy_id`) VALUES (?, ?)',
                        [$newPostId, (int) $termId]
                    );
                }
            }

            // 6. Комментарии: сначала строки, потом родители (id меняются).
            $commentsCount = 0;
            $parents = [];

            foreach ($comments as $comment) {
                $oldId = (int) ($comment['id'] ?? 0);
                $newPostId = $postMap[(int) ($comment['post_id'] ?? 0)] ?? 0;
                if ($oldId <= 0 || $newPostId <= 0) {
                    $skipped++;

                    continue;
                }

                $status = in_array(($comment['status'] ?? 'approved'), ['pending', 'approved', 'spam'], true)
                    ? (string) $comment['status']
                    : 'approved';

                Db::run(
                    "INSERT INTO `comments` (`post_id`, `parent_id`, `user_id`, `author_name`, `author_email`,
                        `content`, `status`, `created_at`, `updated_at`, `edited_at`, `deleted_at`)
                     VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $newPostId,
                        $userMap[(int) ($comment['user_id'] ?? 0)] ?? null,
                        $comment['author_name'] ?? null,
                        $comment['author_email'] ?? null,
                        (string) ($comment['content'] ?? ''),
                        $status,
                        (string) ($comment['created_at'] ?? date('Y-m-d H:i:s')),
                        (string) ($comment['updated_at'] ?? date('Y-m-d H:i:s')),
                        $comment['edited_at'] ?? null,
                        $comment['deleted_at'] ?? null,
                    ]
                );

                $commentMap[$oldId] = (int) Db::run('SELECT LAST_INSERT_ID()')->fetchColumn();
                $parents[$oldId] = (int) ($comment['parent_id'] ?? 0);
                $commentsCount++;
            }

            foreach ($parents as $oldId => $oldParent) {
                $newId = $commentMap[$oldId] ?? 0;
                $newParent = $commentMap[$oldParent] ?? 0;
                if ($newId > 0 && $newParent > 0) {
                    Db::run('UPDATE `comments` SET `parent_id` = ? WHERE `id` = ?', [$newParent, $newId]);
                }
            }

            // 7. Меню.
            $menuCount = 0;
            foreach ($menu as $item) {
                $label = trim((string) ($item['label'] ?? ''));
                if ($label === '') {
                    $skipped++;

                    continue;
                }

                Db::run(
                    "INSERT INTO `menu_items` (`menu`, `label`, `url`, `target`, `sort_order`, `is_active`, `created_at`, `updated_at`)
                     VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())",
                    [
                        (string) ($item['menu'] ?? 'main'),
                        $label,
                        (string) ($item['url'] ?? '/'),
                        (string) ($item['target'] ?? ''),
                        (int) ($item['sort_order'] ?? 0),
                        (int) ($item['is_active'] ?? 1),
                    ]
                );

                $menuCount++;
            }

            Db::run('COMMIT');
        } catch (Throwable $e) {
            try {
                Db::run('ROLLBACK');
            } catch (Throwable) {
                // Откат не удался — сообщение об ошибке важнее.
            }

            return ['ok' => false, 'error' => 'export.import_failed'];
        }

        $omitted = $json['meta']['omitted_settings'] ?? [];
        if (is_array($omitted) && $omitted !== []) {
            $warnings[] = 'export.import_settings_skipped';
        }

        return [
            'ok' => true,
            'posts' => $postsCount,
            'pages' => $pagesCount,
            'comments' => $commentsCount,
            'users' => count($userMap),
            'terms' => $termCount,
            'media' => $mediaCount,
            'menu' => $menuCount,
            'skipped' => $skipped,
            'warnings' => $warnings,
        ];
    }

    /**
     * Прочитать export.json из ZIP или из отдельного файла.
     *
     * @return array{json:array<string,mixed>}|array{error:string}
     */
    private function payload(string $path, ?string $format = null): array
    {
        if (!is_file($path) || filesize($path) === 0 || filesize($path) > self::MAX_BYTES) {
            return ['error' => 'export.import_bad_file'];
        }

        // Формат приходит от вызывающего кода: у временного файла загрузки
        // расширения нет, поэтому по имени пути определять его нельзя.
        $extension = $format !== null
            ? strtolower($format)
            : strtolower(pathinfo($path, PATHINFO_EXTENSION));

        try {
            if ($extension === 'zip') {
                $raw = $this->fromZip($path);
            } else {
                $raw = (string) file_get_contents($path);
            }
        } catch (Throwable) {
            return ['error' => 'export.import_bad_file'];
        }

        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return ['error' => 'export.import_bad_json'];
        }

        $format = (string) ($json['meta']['format'] ?? '');
        if ($format !== self::FORMAT) {
            return ['error' => 'export.import_wrong_format'];
        }

        if ((int) ($json['meta']['format_version'] ?? 0) > 2) {
            return ['error' => 'export.import_newer_format'];
        }

        return ['json' => $json];
    }

    /** Роль для нового пользователя при импорте: не выше прав актора, иначе user. */
    private function importedRole(string $requested, int $actorId): string
    {
        if (!in_array($requested, RoleRegistry::BASE, true) && !isset(RoleRegistry::custom()[$requested])) {
            return 'user';
        }

        $actor = $actorId > 0 ? UserQuery::findById($actorId) : null;
        $actorRole = $actor !== null ? User::role($actor) : '';
        if ($actorRole === '' || !RoleRegistry::canAssignRole($actorRole, null, $requested)) {
            return 'user';
        }

        if ($actorRole !== 'admin'
            && array_diff(Gate::roleCapabilities($requested), Gate::roleCapabilities($actorRole)) !== []
        ) {
            return 'user';
        }

        return $requested;
    }

    private function fromZip(string $path): string
    {
        if (class_exists(\ZipArchive::class)) {
            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('ZIP не открывается.');
            }

            $content = $zip->getFromName('export.json');
            $zip->close();

            if (!is_string($content)) {
                throw new RuntimeException('В архиве нет export.json.');
            }

            return $content;
        }

        if (!class_exists(PharData::class)) {
            throw new RuntimeException('Phar недоступен.');
        }

        // PharData определяет формат по расширению: временный файл загрузки
        // без .zip читаем через копию с правильным именем.
        $archivePath = $path;
        $temp = null;

        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'zip') {
            $temp = (string) tempnam(sys_get_temp_dir(), 'export') . '.zip';
            if (!@copy($path, $temp)) {
                throw new RuntimeException('Не удалось открыть архив.');
            }
            $archivePath = $temp;
        }

        try {
            $archive = new PharData($archivePath);
            if (!isset($archive['export.json'])) {
                throw new RuntimeException('В архиве нет export.json.');
            }

            return (string) $archive['export.json']->getContent();
        } finally {
            if ($temp !== null) {
                @unlink($temp);
            }
        }
    }

    private function uniqueSlug(string $slug, string $title): string
    {
        $slug = trim($slug);
        if ($slug === '') {
            $slug = trim($title) !== '' ? $title : 'item-' . bin2hex(random_bytes(3));
        }

        return Post::uniqueSlug($slug);
    }

    private function uniqueUsername(string $username): string
    {
        $username = trim($username);
        if ($username === '') {
            $username = 'user';
        }

        $base = $username;
        $suffix = 1;

        while (Db::run('SELECT 1 FROM `users` WHERE `username` = ? LIMIT 1', [$username])->fetchColumn() !== false) {
            $suffix++;
            $username = $base . $suffix;
        }

        return $username;
    }
}
