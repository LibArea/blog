<?php

declare(strict_types=1);

/**
 * Сброс демо-стенда: чистое содержимое, известный администратор, дефолтные настройки.
 *
 * Используется по cron (например, раз в сутки) и вручную:
 *   php bin/demo-reset.php --password=DemoPass12345
 */

require __DIR__ . '/../app/Services/Installer.php';
require __DIR__ . '/../app/Services/System/CacheCleaner.php';

$root = dirname(__DIR__);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Только из консоли.\n");
}

$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/u', $arg, $m)) {
        $options[$m[1]] = $m[2] ?? '';
    }
}

$adminEmail = $options['email'] ?? 'admin@example.com';
$adminPassword = $options['password'] ?? 'demo12345';
$siteName = $options['site-name'] ?? 'Демо-блог';

$installer = new \App\Services\Installer($root);

if (!$installer->isInstalled()) {
    exit("Сначала установите блог (bin/install.php).\n");
}

try {
    $pdo = $installer->pdo();
} catch (Throwable $e) {
    exit('Нет подключения к базе: ' . $e->getMessage() . "\n");
}

/** Удалить загруженные файлы и записи медиатеки. */
function clearUploads(string $root, PDO $pdo): int
{
    $count = 0;
    $base = $root . '/public/uploads';
    if (is_dir($base)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            if ($file->isFile() && $file->getFilename() !== '.gitsavethequeen') {
                @unlink($file->getPathname());
                $count++;
            }
        }
    }
    $pdo->exec('DELETE FROM `media`');

    return $count;
}

try {
    $pdo->beginTransaction();

    foreach (['comments', 'term_relationships', 'posts', 'taxonomies'] as $table) {
        $pdo->exec('DELETE FROM `' . $table . '`');
    }
    foreach ([
        'post_meta', 'post_authors', 'post_slugs', 'post_views_daily', 'post_revisions', 'post_autosaves',
        'notifications', 'webmentions',
        'audit_logs', 'rate_limits', 'user_bans', 'auth_attempts', 'banned_ips',
    ] as $table) {
        try {
            $pdo->exec('DELETE FROM `' . $table . '`');
        } catch (Throwable) {
            // Таблицы может не быть в старых схемах.
        }
    }

    $uploaded = clearUploads($root, $pdo);

    // Администратор с известным паролем.
    $stmt = $pdo->prepare('SELECT `id` FROM `users` WHERE `email` = ? LIMIT 1');
    $stmt->execute([$adminEmail]);
    $adminId = (int) ($stmt->fetchColumn() ?: 0);

    if ($adminId === 0) {
        $pdo->prepare(
            'INSERT INTO `users` (`username`, `email`, `password`, `role`, `is_active`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, "admin", 1, NOW(), NOW())'
        )->execute(['admin', $adminEmail, password_hash($adminPassword, PASSWORD_DEFAULT)]);
        $adminId = (int) $pdo->lastInsertId();
    } else {
        $pdo->prepare(
            'UPDATE `users` SET `password` = ?, `role` = "admin", `is_active` = 1, `deleted_at` = NULL,
             `updated_at` = NOW() WHERE `id` = ?'
        )->execute([password_hash($adminPassword, PASSWORD_DEFAULT), $adminId]);
    }

    // Категории и тег.
    $insertTerm = $pdo->prepare(
        'INSERT INTO `taxonomies` (`taxonomy`, `name`, `slug`, `description`, `created_at`)
         VALUES (?, ?, ?, ?, NOW())'
    );
    $insertTerm->execute(['category', 'Новости', 'news', 'Что нового в блоге']);
    $newsId = (int) $pdo->lastInsertId();
    $insertTerm->execute(['category', 'Разработка', 'development', 'Заметки о коде']);
    $devId = (int) $pdo->lastInsertId();
    $insertTerm->execute(['tag', 'HLEB2', 'hleb2', null]);
    $tagId = (int) $pdo->lastInsertId();

    $blocks = static fn (string $text): string => (string) json_encode([
        'time' => (int) (microtime(true) * 1000),
        'blocks' => [
            ['type' => 'paragraph', 'data' => ['text' => $text]],
        ],
        'version' => '2.30.0',
    ], JSON_UNESCAPED_UNICODE);

    $insertPost = $pdo->prepare(
        'INSERT INTO `posts`
            (`type`, `status`, `title`, `slug`, `excerpt`, `content_json`, `author_id`, `published_at`, `created_at`, `updated_at`)
         VALUES ("post", "published", ?, ?, ?, ?, ?, NOW(), NOW(), NOW())'
    );

    $insertPost->execute([
        'Привет, демо!',
        'privet-demo',
        'Этот пост создан установщиком демо-стенда.',
        $blocks('Демонстрационная запись. Здесь можно посмотреть, как выглядит блог, редактор и админка.'),
        $adminId,
    ]);
    $firstPost = (int) $pdo->lastInsertId();

    $insertPost->execute([
        'Как это работает',
        'kak-eto-rabotaet',
        'Короткая инструкция для того, кто пробует демо.',
        $blocks('Контент редактируется в админке через визуальный редактор. Комментарии проходят модерацию, изображения сжимаются в WebP автоматически.'),
        $adminId,
    ]);
    $secondPost = (int) $pdo->lastInsertId();

    $link = $pdo->prepare('INSERT INTO `term_relationships` (`post_id`, `taxonomy_id`) VALUES (?, ?)');
    $link->execute([$firstPost, $newsId]);
    $link->execute([$firstPost, $tagId]);
    $link->execute([$secondPost, $devId]);
    $link->execute([$secondPost, $tagId]);

    $comment = $pdo->prepare(
        'INSERT INTO `comments` (`post_id`, `user_id`, `author_name`, `author_email`, `content`, `status`, `ip_address`, `created_at`)
         VALUES (?, NULL, ?, ?, ?, ?, "127.0.0.1", NOW())'
    );
    $comment->execute([$firstPost, 'Гость', 'guest@example.com', 'Отличная демонстрация, спасибо!', 'approved']);
    $comment->execute([$firstPost, 'Модератор', 'mod@example.com', 'Этот комментарий ждёт одобрения — проверьте раздел «Комментарии».', 'pending']);

    // Настройки: возвращаем значения по умолчанию и включаем демо-режим.
    $set = $pdo->prepare(
        'INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES (?, ?, NOW())
         ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`), `updated_at` = NOW()'
    );
    $set->execute(['site.name', $siteName]);
    $set->execute(['site.description', 'Демонстрационный стенд блога']);
    $set->execute(['site.posts_per_page', '10']);
    $set->execute(['site.registration_enabled', '1']);
    $set->execute(['comments.enabled', '1']);
    $set->execute(['comments.moderation', '1']);
    $set->execute(['comments.guests_allowed', '1']);
    $set->execute(['comments.min_length', '3']);
    $set->execute(['media.max_mb', '12']);
    $set->execute(['media.quality', '82']);
    $set->execute(['seo.title_template', '{title} — {site}']);
    $set->execute(['service.maintenance', '0']);
    $set->execute(['service.demo', '1']);

    $pdo->commit();

    // Старые страницы, шаблоны и маршруты не должны пережить сброс демо.
    $cache = \App\Services\System\CacheCleaner::clear(true);

    echo "Демо сброшено: постов 2, комментариев 2 (1 ждёт модерации), категорий 2, тегов 1.\n";
    echo "Очищено файлов кэша: {$cache['files']}.\n";
    echo "Удалено файлов загрузок: {$uploaded}.\n";
    echo "Вход: {$adminEmail} / {$adminPassword}\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    exit('Ошибка сброса: ' . $e->getMessage() . "\n");
}
