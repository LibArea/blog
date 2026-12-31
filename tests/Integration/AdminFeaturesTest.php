<?php

declare(strict_types=1);

use App\Services\Export\ContentImport;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestApp.php';
require_once __DIR__ . '/Support/TestClient.php';

/**
 * Интеграционные проверки админки: реальный PHP-сервер, отдельная база,
 * установка через мастер. Тесты пропускаются, если MySQL недоступен.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
final class AdminFeaturesTest extends TestCase
{
    private static ?TestApp $app = null;
    private static string $skip = '';

    private TestClient $client;

    public static function setUpBeforeClass(): void
    {
        $env = TestApp::databaseEnv();

        if (!TestApp::databaseAvailable($env)) {
            self::$skip = 'MySQL недоступен — интеграционные тесты пропущены.';

            return;
        }

        try {
            self::$app = TestApp::create();
        } catch (Throwable $e) {
            self::$skip = 'Не удалось подготовить тестовый стенд: ' . $e->getMessage();
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$app?->stop();
        self::$app = null;
    }

    protected function setUp(): void
    {
        if (self::$app === null) {
            $reason = self::$skip !== '' ? self::$skip : 'Тестовый стенд не создан.';

            // Пропускаем штатные случаи; сбой подготовки стенда — ошибка CI.
            if (!str_starts_with($reason, 'Не удалось подготовить тестовый стенд')) {
                $this->markTestSkipped($reason);
            }

            $this->fail($reason);
        }

        $this->client = self::$app->client();
        $this->client->login();

        // Политика 2FA по умолчанию в тестах — без обязательных ролей:
        // иначе админ без TOTP не попадёт в админку. Тесты 2FA включают
        // требование сами и в конце возвращают пустое значение.
        self::$app->pdo()->exec(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('auth.totp_required_roles','')
             ON DUPLICATE KEY UPDATE setting_value = ''"
        );
    }

    public function testAdminPagesOpen(): void
    {
        foreach (['/admin', '/admin/entries', '/admin/status', '/admin/media', '/admin/tags', '/admin/comments'] as $path) {
            $this->assertSame(200, $this->client->get($path)['status'], $path);
        }
    }

    /** Выпадающий список колокольчика и отметка одного уведомления. */
    public function testNotificationsDropdownAndSingleRead(): void
    {
        $pdo = self::$app->pdo();
        $pdo->prepare("INSERT INTO notifications (user_id, type, url, data_json, created_at)
            VALUES (1, 'comment.reply', '/', ?, NOW())")
            ->execute([json_encode(['author' => 'Пётр'], JSON_UNESCAPED_UNICODE)]);
        $id = (int) $pdo->lastInsertId();

        $home = $this->client->get('/')['body'];
        $this->assertStringContainsString('data-notify-menu', $home);
        $this->assertStringContainsString('notify-menu__panel', $home);

        $page = $this->client->get('/notifications')['body'];
        $token = $this->client->csrf($page);
        $result = $this->client->request('/notifications/read', ['csrf' => $token, 'id' => (string) $id], false);

        $this->assertSame(302, $result['status']);
        $readAt = $pdo->query('SELECT read_at FROM notifications WHERE id = ' . $id)->fetchColumn();
        $this->assertNotNull($readAt);
    }

    /** Настройка notify_activity выключает уведомления о комментариях к статье. */
    public function testNotifyActivitySuppressesPostCommentNotification(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec('UPDATE users SET notify_activity = 0 WHERE id = 1');

        $postId = $this->createPost(['title' => 'Пост без уведомлений', 'slug' => 'no-notify-' . bin2hex(random_bytes(2))]);
        $pdo->prepare("INSERT INTO comments (entry_id, user_id, author_name, content, status, created_at, updated_at)
            VALUES (?, NULL, 'Гость', 'Тихий комментарий', 'pending', NOW(), NOW())")
            ->execute([$postId]);
        $commentId = (int) $pdo->lastInsertId();

        $before = (int) $pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = 1 AND type = 'post.comment'")->fetchColumn();

        $csrf = $this->client->csrf($this->client->get('/admin/comments')['body']);
        $this->client->request('/admin/comments/status', [
            'csrf' => $csrf, 'id' => (string) $commentId, 'status' => 'approved',
        ], false);

        $after = (int) $pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = 1 AND type = 'post.comment'")->fetchColumn();
        $this->assertSame($before, $after);

        $pdo->exec('UPDATE users SET notify_activity = 1 WHERE id = 1');
    }

    /** Страницы кабинета: секции настроек и общий каркас у 2FA. */
    public function testAccountLayoutSectionsAndTotpPage(): void
    {
        $account = $this->client->get('/account')['body'];
        $this->assertStringContainsString('account-section', $account);
        $this->assertStringContainsString('name="notify_activity"', $account);

        $totp = $this->client->get('/account/totp/setup')['body'];
        $this->assertStringContainsString('nav-underline', $totp);
    }
    /** Системное уведомление (сбой бэкапа) отображается с текстом ошибки. */
    public function testSystemNotificationIsRendered(): void
    {
        $pdo = self::$app->pdo();
        $data = json_encode(['error' => 'Нет места на диске', 'count' => 2], JSON_UNESCAPED_UNICODE);

        $pdo->prepare("INSERT INTO notifications (user_id, type, url, data_json, created_at)
            VALUES (1, 'system.backup_failed', '/admin/status', ?, NOW())")
            ->execute([$data]);

        $body = $this->client->get('/notifications')['body'];

        $this->assertStringContainsString('резервную копию', $body);
        $this->assertStringContainsString('Нет места на диске', $body);
        $this->assertStringContainsString('(2)', $body);
    }

    /** Страницы кабинета используют общий каркас с вкладками. */
    public function testAccountPagesShareTabs(): void
    {
        foreach (['/account', '/account/comments', '/notifications'] as $path) {
            $body = $this->client->get($path)['body'];
            $this->assertStringContainsString('nav-underline', $body, $path);
            $this->assertStringContainsString('href="/account/comments"', $body, $path);
            $this->assertStringContainsString('href="/notifications"', $body, $path);
        }
    }

    /** Уведомления: событие одобрения, страница и «прочитать все». */
    public function testNotificationsAppearAndCanBeMarkedRead(): void
    {
        $pdo = self::$app->pdo();
        $postId = $this->createPost([
            'title' => 'Пост для уведомлений',
            'slug' => 'notify-post-' . bin2hex(random_bytes(2)),
        ]);

        $pdo->prepare("INSERT INTO comments (entry_id, user_id, author_name, content, status, created_at, updated_at)
            VALUES (?, NULL, 'Гость', 'Комментарий гостя', 'pending', NOW(), NOW())")
            ->execute([$postId]);
        $commentId = (int) $pdo->lastInsertId();

        // Публикуем комментарий через админку — это должно создать уведомление автору поста.
        $adminPage = $this->client->get('/admin/comments')['body'];
        $csrf = $this->client->csrf($adminPage);
        $this->client->request('/admin/comments/status', [
            'csrf' => $csrf,
            'id' => (string) $commentId,
            'status' => 'approved',
        ], false);

        $notified = (int) $pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = 1")->fetchColumn();
        $this->assertGreaterThan(0, $notified);

        $page = $this->client->get('/notifications')['body'];
        $this->assertStringContainsString('Пост для уведомлений', $page);
        $this->assertStringContainsString('Гость', $page);

        // Колокольчик есть в шапке у авторизованного.
        $this->assertStringContainsString('notify-bell', $this->client->get('/')['body']);

        $token = $this->client->csrf($page);
        $result = $this->client->request('/notifications/read-all', ['csrf' => $token], false);
        $this->assertSame(302, $result['status']);

        $after = $this->client->get('/notifications')['body'];
        $this->assertStringContainsString('Непрочитанных нет', $after);
    }

    /** Комментарии на модерации агрегируются в одно непрочитанное уведомление со счётчиком. */
    public function testPendingCommentsAggregateIntoOneNotification(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("DELETE FROM notifications WHERE type = 'comment.pending'");

        $postId = $this->createPost(['title' => 'Пост для агрегации']);
        $slug = (string) $pdo->query('SELECT slug FROM entries WHERE id = ' . $postId)->fetchColumn();

        // Гость без сессии: у него своя cookie-сессия, комментарии уходят на модерацию.
        $guest = new TestClient(self::$app);
        $this->assertStringContainsString('name="comment_started"', $guest->get('/' . $slug)['body']);

        foreach (['Первый вопрос гостя', 'Второй вопрос гостя'] as $text) {
            $guest->request('/comment', [
                'slug' => $slug,
                'content' => $text,
                'author_name' => 'Гость',
                'author_email' => 'guest@example.com',
                'comment_started' => (string) (time() - 30),
                'website' => '',
                'csrf' => $guest->csrfCookie(),
            ], false);
        }

        $pending = (int) $pdo->query(
            "SELECT COUNT(*) FROM comments WHERE entry_id = " . $postId . " AND status = 'pending'"
        )->fetchColumn();
        $this->assertSame(2, $pending, 'оба комментария должны ждать модерации');

        $rows = $pdo->query(
            "SELECT id, data_json, read_at FROM notifications
             WHERE user_id = 1 AND type = 'comment.pending'"
        )->fetchAll();
        $this->assertCount(1, $rows, 'ролевое уведомление должно быть одно');
        $this->assertNull($rows[0]['read_at']);

        $data = json_decode((string) $rows[0]['data_json'], true);
        $this->assertIsArray($data);
        $this->assertSame(2, (int) ($data['count'] ?? 0), 'счётчик агрегата должен вырасти до двух');
    }

    /** Очистка уведомлений: старые удаляются, свежие и граница сроков остаются. */
    public function testPurgeRemovesOnlyStaleNotifications(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec('DELETE FROM notifications WHERE user_id = 1');

        $insert = $pdo->prepare(
            "INSERT INTO notifications (user_id, type, url, data_json, read_at, created_at)
             VALUES (1, 'system.maintenance_failed', '/notifications', '{}', ?, ?)"
        );
        $old = date('Y-m-d H:i:s', time() - 200 * 86400);
        $ancient = date('Y-m-d H:i:s', time() - 400 * 86400);
        $fresh = date('Y-m-d H:i:s', time() - 60);

        $insert->execute([$old, $old]);          // прочитанное, старше 90 дней — удалить
        $insert->execute([null, $ancient]);      // непрочитанное, старше 180 дней — удалить
        $insert->execute([null, $fresh]);        // свежее — остаётся

        $token = $this->client->csrf($this->client->get('/admin/status')['body']);
        $result = $this->client->request('/admin/status/cron', ['csrf' => $token], false);
        $this->assertSame(302, $result['status']);

        $left = $pdo->query('SELECT created_at FROM notifications WHERE user_id = 1')->fetchAll();
        $this->assertCount(1, $left, 'должно остаться только свежее уведомление');
        $this->assertSame($fresh, $left[0]['created_at']);
    }

    /** Кнопка «Запустить обслуживание сейчас» на странице «Состояние». */
    public function testCronTestButtonRunsMaintenance(): void
    {
        $page = $this->client->get('/admin/status')['body'];
        $token = $this->client->csrf($page);

        $result = $this->client->request('/admin/status/cron', ['csrf' => $token], false);

        $this->assertSame(302, $result['status']);
        $this->assertStringContainsString('/admin/status', $result['location']);

        // В отчёте — имя созданного архива, значит обслуживание реально выполнилось.
        $after = $this->client->get('/admin/status')['body'];
        $this->assertStringContainsString('backup-', $after);
    }

    /**
     * Публичные страницы, задевающие EntryQuery (лента, поиск, архив, автор,
     * ленты). Ловят сломанный SQL в выборках, которые юнит-тесты не трогают.
     */
    public function testPublicPagesRenderWithoutSqlErrors(): void
    {
        foreach (['/', '/?page=2', '/search?q=ab', '/search?q=a', '/archive', '/feed'] as $path) {
            $this->assertSame(200, $this->client->get($path)['status'], $path);
        }
    }

    public function testTwoFactorSetupPageShowsQrAndSecret(): void
    {
        $body = $this->client->get('/account/totp/setup')['body'];

        $this->assertStringContainsString('data:image/svg+xml;base64,', $body);
        $this->assertStringContainsString('otpauth://totp/', $body);
        $this->assertStringContainsString('id="totp-secret"', $body);
    }

    /**
     * Шапка: у авторизованного — аватар/ник с выпадающим меню,
     * у анонимного — ссылки входа и регистрации.
     */
    public function testHeaderUserMenuForLoggedInAndAnonymous(): void
    {
        $body = $this->client->get('/')['body'];

        $this->assertStringContainsString('data-user-menu', $body);
        $this->assertStringContainsString('user-menu__panel', $body);
        $this->assertStringContainsString('href="/account"', $body);
        $this->assertStringContainsString('href="/author/', $body);

        // Админ видит ссылку в админку и модерацию.
        $this->assertStringContainsString('href="/admin"', $body);
        $this->assertStringContainsString('href="/admin/comments"', $body);
        $this->assertStringContainsString('action="/logout"', $body);

        $anonymous = self::$app->client()->get('/')['body'];
        $this->assertStringNotContainsString('data-user-menu', $anonymous);
        $this->assertStringContainsString('href="/login"', $anonymous);
    }

    /**
     * То же меню в теме Habra: партиал общий, стили темы свои.
     */
    public function testHeaderUserMenuRendersInHabraTheme(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('site.theme','habra')
            ON DUPLICATE KEY UPDATE setting_value = 'habra'");

        try {
            $body = $this->client->get('/')['body'];

            $this->assertStringContainsString('h-auth-links', $body);
            $this->assertStringContainsString('user-menu__toggle', $body);
            $this->assertStringContainsString('href="/admin"', $body);
        } finally {
            $pdo->exec("UPDATE settings SET setting_value = 'default' WHERE setting_key = 'site.theme'");
        }
    }

    /** Блок «Карточка статьи»: админский эндпоинт отдаёт только опубликованную статью. */
    public function testPostLinkPreviewReturnsPublishedPostOnly(): void
    {
        $pdo = self::$app->pdo();
        $slug = 'link-card-' . bin2hex(random_bytes(3));
        $title = 'Статья для карточки';
        $draftSlug = 'link-card-draft-' . bin2hex(random_bytes(3));
        $sourceSlug = 'link-card-source-' . bin2hex(random_bytes(3));

        $postId = $this->createPost([
            'title' => $title,
            'slug' => $slug,
            'excerpt' => 'Короткий анонс для карточки',
        ]);
        $this->createPost([
            'title' => 'Черновик',
            'slug' => $draftSlug,
            'status' => 'draft',
            'published_at' => null,
        ]);
        $this->createPost([
            'title' => 'Источник карточки',
            'slug' => $sourceSlug,
            'content_json' => json_encode(['time' => 0, 'blocks' => [[
                'type' => 'postLink',
                'data' => [
                    'post_id' => $postId,
                    'url' => '/' . $slug,
                    'title' => $title,
                    'excerpt' => 'Короткий анонс для карточки',
                    'image' => '',
                ],
            ]]], JSON_UNESCAPED_UNICODE),
        ]);

        try {
            $response = $this->client->get('/admin/entries/link-preview?url=' . rawurlencode('/' . $slug));
            $this->assertSame(200, $response['status']);
            $data = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

            $this->assertTrue($data['ok'] ?? false);
            $this->assertSame($postId, $data['post']['post_id'] ?? null);
            $this->assertSame($title, $data['post']['title'] ?? null);
            $this->assertSame('/' . $slug, $data['post']['url'] ?? null);
            $this->assertSame('Короткий анонс для карточки', $data['post']['excerpt'] ?? null);

            $draft = $this->client->get('/admin/entries/link-preview?url=' . rawurlencode('/' . $draftSlug));
            $draftData = json_decode($draft['body'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertFalse($draftData['ok'] ?? true);
            $this->assertSame('not_found', $draftData['error'] ?? null);

            $external = $this->client->get('/admin/entries/link-preview?url=' . rawurlencode('https://evil.example/' . $slug));
            $externalData = json_decode($external['body'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertFalse($externalData['ok'] ?? true);

            $source = $this->client->get('/' . $sourceSlug);
            $this->assertSame(200, $source['status']);
            $this->assertStringContainsString('class="post-link-card"', $source['body']);
            $this->assertStringContainsString('href="/' . $slug . '"', $source['body']);
            $this->assertStringContainsString($title, $source['body']);
            $this->assertStringContainsString('Короткий анонс для карточки', $source['body']);
        } finally {
            $pdo->exec("DELETE FROM entries WHERE slug IN ('" . $slug . "', '" . $draftSlug . "', '" . $sourceSlug . "')");
        }
    }

    public function testHealthzReturnsJsonWithoutDebugPanel(): void
    {
        $response = $this->client->get('/healthz');

        $this->assertSame(200, $response['status']);

        $data = json_decode($response['body'], true);
        $this->assertIsArray($data);
        $this->assertSame('ok', $data['status']);
        $this->assertArrayHasKey('time', $data);
        $this->assertStringNotContainsString('hl-debugpan', $response['body']);
    }

    public function testTagSuggestionsUseExistingTagsAndCounts(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("INSERT INTO taxonomies (taxonomy, name, slug, created_at) VALUES ('tag', 'Интеграция', 'integraciya', NOW())");
        $tagId = (int) $pdo->lastInsertId();

        $postId = $this->createPost(['title' => 'Пост с тегом', 'slug' => 'post-s-tagom']);
        $pdo->exec("INSERT INTO term_relationships (entry_id, taxonomy_id) VALUES ($postId, $tagId)");

        $response = $this->client->get('/admin/tags/suggest?q=' . rawurlencode('интегр'));
        $data = json_decode($response['body'], true);

        $this->assertSame(200, $response['status']);
        $this->assertIsArray($data['items'] ?? null);
        $this->assertNotEmpty($data['items']);
        $this->assertSame('Интеграция', $data['items'][0]['name']);
        $this->assertSame(1, $data['items'][0]['count']);
    }

    public function testMediaPickerSupportsTabsAndSearch(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("INSERT INTO media (disk, path, mime, width, height, bytes, alt, created_at)
                    VALUES ('local', 'uploads/2026/12/it-test.webp', 'image/webp', 800, 600, 1000, 'Тестовая картинка', NOW())");

        $recent = json_decode($this->client->get('/admin/media/picker?tab=recent')['body'], true);
        $this->assertSame('recent', $recent['tab']);
        $this->assertNotEmpty($recent['items']);
        $this->assertArrayHasKey('thumb', $recent['items'][0]);
        $this->assertArrayHasKey('upload_url', $recent);

        $search = json_decode($this->client->get('/admin/media/picker?tab=all&q=it-test')['body'], true);
        $this->assertSame('all', $search['tab']);
        $this->assertNotEmpty($search['items']);

        $empty = json_decode($this->client->get('/admin/media/picker?tab=all&q=' . rawurlencode('неттакого'))['body'], true);
        $this->assertSame([], $empty['items']);
    }

    public function testScheduledFilterAndDashboardBlock(): void
    {
        $pdo = self::$app->pdo();
        $postId = $this->createPost([
            'title' => 'Будущая публикация',
            'slug' => 'future-post',
            'published_at' => date('Y-m-d H:i:s', time() + 2 * 86400),
        ]);

        $scheduled = $this->client->get('/admin/entries?status=scheduled')['body'];
        $this->assertStringContainsString('Будущая публикация', $scheduled);

        $published = $this->client->get('/admin/entries?status=published')['body'];
        $this->assertStringNotContainsString('Будущая публикация', $published);

        $dashboard = $this->client->get('/admin')['body'];
        $this->assertStringContainsString('Запланировано на неделю', $dashboard);
        $this->assertStringContainsString('Будущая публикация', $dashboard);

        $public = $this->client->get('/future-post')['status'];
        $this->assertSame(404, $public, 'Отложенная запись не должна открываться публично');
        $this->assertGreaterThan(0, $postId);
    }

    public function testPublicPostHasSingleJsonLdAndCleanCanonical(): void
    {
        $this->createPost(['title' => 'SEO запись', 'slug' => 'seo-zapis']);

        $response = $this->client->get('/seo-zapis');
        $this->assertSame(200, $response['status']);

        $this->assertSame(1, substr_count($response['body'], 'BlogPosting'));
        $this->assertSame(1, substr_count($response['body'], 'application/ld+json'));
        $this->assertSame(1, substr_count($response['body'], 'rel="canonical"'));
        $this->assertStringContainsString('<link rel="canonical" href="http://', $response['body']);
        $this->assertStringNotContainsString('utm_source', $response['body']);
    }

    public function testJsonFeedIsValidJsonFeedV11(): void
    {
        $this->createPost(['title' => 'Запись для JSON Feed', 'slug' => 'json-feed-post']);

        $response = $this->client->get('/feed.json');
        $this->assertSame(200, $response['status']);

        $feed = json_decode($response['body'], true);
        $this->assertIsArray($feed);
        $this->assertSame('https://jsonfeed.org/version/1.1', $feed['version']);
        $this->assertArrayHasKey('items', $feed);
        $this->assertNotEmpty($feed['items']);

        $titles = array_column($feed['items'], 'title');
        $this->assertContains('Запись для JSON Feed', $titles);
    }

    public function testCategoryFeedReturnsRssForTheCategory(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("INSERT INTO taxonomies (taxonomy, name, slug, created_at) VALUES ('category', 'Питание', 'pitanie', NOW())");
        $taxId = (int) $pdo->lastInsertId();

        $postId = $this->createPost(['title' => 'Пост из категории', 'slug' => 'post-iz-kategorii']);
        $pdo->exec("INSERT INTO term_relationships (entry_id, taxonomy_id) VALUES ($postId, $taxId)");

        $globalFeed = $this->client->get('/feed');
        $this->assertSame(200, $globalFeed['status']);
        $this->assertStringContainsString('<rss version="2.0"', $globalFeed['body']);
        $this->assertStringContainsString('Пост из категории', $globalFeed['body']);

        $response = $this->client->get('/category/pitanie/feed');
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('<rss version="2.0"', $response['body']);
        $this->assertStringContainsString('Питание', $response['body']);
        $this->assertStringContainsString('Пост из категории', $response['body']);
        $this->assertStringContainsString('/category/pitanie/feed', $response['body']);

        $missing = $this->client->get('/category/net-takoy/feed');
        $this->assertSame(404, $missing['status']);
    }

    public function testWebmentionReceiveModerateAndDisplay(): void
    {
        $pdo = self::$app->pdo();
        // Включить Webmention, модерацию, без проверки источника (localhost недоступен извне).
        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES
            ('webmention.enabled','1'),('webmention.moderation','1'),('webmention.verify_source','0')
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");

        $postId = $this->createPost(['title' => 'Пост про вебменшен', 'slug' => 'webmention-post']);
        $target = self::$app->url('/webmention-post');
        $source = 'https://takolet.example/post/1';

        // Отправляем входящий Webmention, будто внешний сайт сослался на пост.
        $result = $this->client->request(self::$app->url('/webmention'), [
            'source' => $source,
            'target' => $target,
        ], false);
        $this->assertSame(202, $result['status'], $result['body']);

        // Упоминание появилось на модерации.
        $row = $pdo->query("SELECT id, entry_id AS post_id, source, status FROM webmentions WHERE source = '$source'")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertSame('pending', $row['status']);
        $this->assertSame($postId, (int) $row['post_id']);

        // В админке виден список и вкладка.
        $adminPage = $this->client->get('/admin/webmentions')['body'];
        $this->assertStringContainsString($source, $adminPage);

        // Одобряем.
        $token = $this->client->csrf($adminPage);
        $this->client->request('/admin/webmentions/status', [
            'csrf' => $token,
            'id' => (string) $row['id'],
            'status' => 'approved',
        ], false);

        // Публичная страница показывает блок «Обсуждение в вебе».
        $public = $this->client->get('/webmention-post')['body'];
        $this->assertStringContainsString('Обсуждение в вебе', $public);
        $this->assertStringContainsString($source, $public);
    }

    public function testWebmentionRejectsBadTarget(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES
            ('webmention.enabled','1'),('webmention.verify_source','0')
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");

        $result = $this->client->request(self::$app->url('/webmention'), [
            'source' => 'https://external.example/foo',
            'target' => self::$app->url('/ne-sushchestvuyushchiy-post'),
        ], false);
        $this->assertSame(400, $result['status']);
    }

    public function testWebmentionDisabledRejects(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES
            ('webmention.enabled','0')
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");

        $this->createPost(['title' => 'Пост без вебменшена', 'slug' => 'no-webmention']);

        $result = $this->client->request(self::$app->url('/webmention'), [
            'source' => 'https://external.example/foo',
            'target' => self::$app->url('/no-webmention'),
        ], false);
        $this->assertSame(400, $result['status']);
    }

    public function testMastodonRelMeAppearsWhenConfigured(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES
            ('webmention.mastodon_url','https://mastodon.social/@itadmin')
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");

        $this->createPost(['title' => 'Пост с rel me', 'slug' => 'rel-me-post']);

        $public = $this->client->get('/rel-me-post')['body'];
        $this->assertStringContainsString('<link rel="me" href="https://mastodon.social/@itadmin">', $public);
        $this->assertStringContainsString('rel="noopener me"', $public);

        // Пустой URL — rel="me" не выводится.
        $pdo->exec("UPDATE settings SET setting_value = '' WHERE setting_key = 'webmention.mastodon_url'");
        $publicEmpty = $this->client->get('/rel-me-post')['body'];
        $this->assertStringNotContainsString('rel="me" href=', $publicEmpty);
    }

    public function testPluginHookInjectsIntoPostContent(): void
    {
        $dir = self::$app->dir . '/plugins/hooks-demo';
        @mkdir($dir, 0777, true);
        file_put_contents($dir . '/plugin.json', json_encode([
            'name' => 'Hooks demo',
            'version' => '1.0.0',
            'api' => 1,
            'class' => 'Plugins\\HooksDemo\\Plugin',
            'file' => 'plugin.php',
        ], JSON_UNESCAPED_SLASHES));
        file_put_contents($dir . '/plugin.php', '<?php
namespace Plugins\\HooksDemo;
use App\\Services\\Plugins\\AbstractPlugin;
final class Plugin extends AbstractPlugin
{
    public function register(): void
    {
        $this->addAction("entry.content.after", function (): void {
            echo "<div id=\"hooks-demo-marker\">HOOK_WORKS</div>";
        });
    }
}');

        // Ставим плагин активным и публикуем пост.
        $pdo = self::$app->pdo();
        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES
            ('plugins.enabled', '[\"hooks-demo\"]')
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $this->createPost(['title' => 'Пост с хуком', 'slug' => 'post-s-hukom']);

        $body = $this->client->get('/post-s-hukom')['body'];
        $this->assertStringContainsString('HOOK_WORKS', $body);
        $this->assertStringContainsString('hooks-demo-marker', $body);
    }

    public function testTwoFactorLoginRequiresCodeForAdmin(): void
    {
        $pdo = self::$app->pdo();
        $adminId = (int) $pdo->query("SELECT id FROM users WHERE role='admin' ORDER BY id LIMIT 1")->fetchColumn();
        $snapshot = $this->snapshotTwoFactor($adminId);

        try {
            // Включаем 2FA для админа напрямую в БД (модель в тест-процессе без HLEB не работает).
            $secret = \App\Services\Security\Totp::generateSecret();
            $recovery = \App\Services\Security\Totp::generateRecoveryCodes();
            $hashes = array_map(static fn (array $c) => $c['hash'], $recovery);
            $pdo->prepare("UPDATE users SET totp_enabled=1, totp_secret=?, totp_recovery=? WHERE id=?")
                ->execute([
                    \App\Services\Security\Totp::encrypt($secret),
                    (string) json_encode($hashes),
                    $adminId,
                ]);

            // Политика: требовать и разрешать 2FA для админа.
            $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES
                ('auth.totp_required_roles','admin'),('auth.totp_allowed_roles','admin')
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");

            $client = self::$app->client();
            $loginPage = $client->get('/login')['body'];
            $token = $client->csrf($loginPage);

            $afterPass = $client->request('/login', [
                'csrf' => $token,
                'email' => self::$app->email,
                'password' => self::$app->password,
            ], false);
            $this->assertSame(302, $afterPass['status']);
            $this->assertStringContainsString('/login/2fa', $afterPass['location']);

            // Без кода вход не завершён: /account ведёт на /login.
            $accountRedirect = $client->request('/account', null, false);
            $this->assertSame(302, $accountRedirect['status']);
            $this->assertStringContainsString('/login', $accountRedirect['location']);

            $twoFaPage = $client->get('/login/2fa')['body'];
            $twoFaToken = $client->csrf($twoFaPage);
            $bad = $client->request('/login/2fa', [
                'csrf' => $twoFaToken,
                'code' => '000000',
            ], false);
            // Неверный код → возврат на форму (редирект), вход не выполнен.
            $this->assertSame(302, $bad['status']);
            $this->assertStringContainsString('/login/2fa', $bad['location']);

            $code = \App\Services\Security\Totp::code($secret, time());
            $good = $client->request('/login/2fa', [
                'csrf' => $twoFaToken,
                'code' => $code,
            ], false);
            $this->assertSame(302, $good['status']);
            $this->assertStringContainsString('/account', $good['location']);
        } finally {
            $this->restoreTwoFactor($adminId, $snapshot);
        }
    }

    public function testTwoFactorRecoveryCodeAllowsLogin(): void
    {
        $pdo = self::$app->pdo();
        $adminId = (int) $pdo->query("SELECT id FROM users WHERE role='admin' ORDER BY id LIMIT 1")->fetchColumn();
        $snapshot = $this->snapshotTwoFactor($adminId);

        try {
            $secret = \App\Services\Security\Totp::generateSecret();
            $recovery = \App\Services\Security\Totp::generateRecoveryCodes();
            $hashes = array_map(static fn (array $c) => $c['hash'], $recovery);
            $pdo->prepare("UPDATE users SET totp_enabled=1, totp_secret=?, totp_recovery=? WHERE id=?")
                ->execute([
                    \App\Services\Security\Totp::encrypt($secret),
                    (string) json_encode($hashes),
                    $adminId,
                ]);
            $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES
                ('auth.totp_required_roles','admin'),('auth.totp_allowed_roles','admin')
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");

            $client = self::$app->client();
            $token = $client->csrf($client->get('/login')['body']);
            $client->request('/login', [
                'csrf' => $token, 'email' => self::$app->email, 'password' => self::$app->password,
            ], false);

            $twoFaPage = $client->get('/login/2fa')['body'];
            $twoFaToken = $client->csrf($twoFaPage);

            $ok = $client->request('/login/2fa', [
                'csrf' => $twoFaToken,
                'code' => $recovery[0]['plain'],
            ], false);

            $this->assertSame(302, $ok['status']);
            $this->assertStringContainsString('/account', $ok['location']);

            $stored = $pdo->query('SELECT totp_recovery FROM users WHERE id = ' . $adminId)->fetchColumn();
            $this->assertSame(9, count(json_decode((string) $stored, true)));
        } finally {
            $this->restoreTwoFactor($adminId, $snapshot);
        }
    }

    /** @return array{user:array<string,mixed>,settings:array<string,string>} */
    private function snapshotTwoFactor(int $adminId): array
    {
        $pdo = self::$app->pdo();
        $user = $pdo->query(
            'SELECT totp_enabled, totp_secret, totp_recovery FROM users WHERE id = ' . $adminId
        )->fetch(PDO::FETCH_ASSOC);
        $settings = [];
        $rows = $pdo->query(
            "SELECT setting_key, setting_value FROM settings
             WHERE setting_key IN ('auth.totp_required_roles', 'auth.totp_allowed_roles')"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $settings[(string) $row['setting_key']] = (string) $row['setting_value'];
        }

        return ['user' => is_array($user) ? $user : [], 'settings' => $settings];
    }

    /** @param array{user:array<string,mixed>,settings:array<string,string>} $snapshot */
    private function restoreTwoFactor(int $adminId, array $snapshot): void
    {
        $pdo = self::$app->pdo();
        $pdo->prepare('UPDATE users SET totp_enabled=?, totp_secret=?, totp_recovery=? WHERE id=?')
            ->execute([
                (int) ($snapshot['user']['totp_enabled'] ?? 0),
                $snapshot['user']['totp_secret'] ?? null,
                $snapshot['user']['totp_recovery'] ?? null,
                $adminId,
            ]);
        foreach (['auth.totp_required_roles', 'auth.totp_allowed_roles'] as $key) {
            $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([$key]);
            if (array_key_exists($key, $snapshot['settings'])) {
                $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)')
                    ->execute([$key, $snapshot['settings'][$key]]);
            }
        }
    }

    public function testAuthorPageShowsAuthoredPostsAndHidesWhenDisabled(): void
    {
        $pdo = self::$app->pdo();
        $adminId = (int) $pdo->query("SELECT id FROM users WHERE role='admin' ORDER BY id LIMIT 1")->fetchColumn();
        $username = $pdo->query("SELECT username FROM users WHERE id = " . $adminId)->fetchColumn();

        $this->createPost(['title' => 'Пост от автора', 'slug' => 'author-post', 'author_id' => $adminId]);

        // Страница открыта по умолчанию.
        $page = $this->client->get('/author/' . $username)['body'];
        $this->assertStringContainsString('Пост от автора', $page);
        $this->assertStringContainsString($username, $page);

        // Автор скрыл страницу → 404.
        $pdo->prepare("UPDATE users SET show_author_page = 0 WHERE id = ?")->execute([$adminId]);
        $hidden = $this->client->get('/author/' . $username);
        $this->assertSame(404, $hidden['status']);

        // Вернуть обратно, чтобы не ломать другие тесты.
        $pdo->prepare("UPDATE users SET show_author_page = 1 WHERE id = ?")->execute([$adminId]);
    }

    public function testRevisionDiffShowsChanges(): void
    {
        $pdo = self::$app->pdo();
        $postId = $this->createPost(['title' => 'Текущий заголовок', 'slug' => 'diff-post']);

        $content = json_encode(['time' => 0, 'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Старый текст']]]], JSON_UNESCAPED_UNICODE);
        $pdo->prepare("INSERT INTO entry_revisions (entry_id, title, content_json, created_by, reason, created_at)
                       VALUES (?, 'Прежний заголовок', ?, 1, 'save', NOW())")
            ->execute([$postId, $content]);
        $revisionId = (int) $pdo->lastInsertId();

        $response = $this->client->get('/admin/entries/' . $postId . '/revisions/' . $revisionId . '/diff');

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Прежний заголовок', $response['body']);
        $this->assertStringContainsString('Текущий заголовок', $response['body']);
        $this->assertStringContainsString('изменено', $response['body']);
        $this->assertStringNotContainsString('hl-debugpan', $response['body']);
    }

    public function testCommentTextCanBeEdited(): void
    {
        $pdo = self::$app->pdo();
        $postId = $this->createPost(['title' => 'Пост с комментарием', 'slug' => 'comment-post']);

        $pdo->prepare("INSERT INTO comments (entry_id, user_id, content, status, created_at, updated_at)
                       VALUES (?, 1, 'Исходный текст комментария', 'approved', NOW(), NOW())")
            ->execute([$postId]);
        $commentId = (int) $pdo->lastInsertId();

        $page = $this->client->get('/admin/comments')['body'];
        $token = $this->client->csrf($page);
        $this->assertNotSame('', $token);

        $result = $this->client->request('/admin/comments/update', [
            'csrf' => $token,
            'id' => (string) $commentId,
            'content' => 'Изменённый текст комментария',
        ], false);

        $this->assertSame(302, $result['status']);

        $content = $pdo->query('SELECT content FROM comments WHERE id = ' . $commentId)->fetchColumn();
        $this->assertSame('Изменённый текст комментария', $content);

        $audit = $pdo->query("SELECT action FROM audit_logs ORDER BY id DESC LIMIT 1")->fetchColumn();
        $this->assertSame('comment.update', $audit);
    }

    public function testMediaCoverCanBeAssignedToPost(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("INSERT INTO media (disk, path, mime, width, height, bytes, alt, created_at)
                    VALUES ('local', 'uploads/2026/12/cover-test.webp', 'image/webp', 800, 600, 1000, 'Обложка', NOW())");
        $mediaId = (int) $pdo->lastInsertId();

        $postId = $this->createPost(['title' => 'Пост с обложкой', 'slug' => 'post-s-oblozhkoy']);

        $page = $this->client->get('/admin/media')['body'];
        $token = $this->client->csrf($page);
        $this->assertNotSame('', $token);

        $result = $this->client->request('/admin/media/cover', [
            'csrf' => $token,
            'media_id' => (string) $mediaId,
            'entry_id' => (string) $postId,
        ], false);

        $this->assertSame(302, $result['status']);

        $coverId = $pdo->query('SELECT cover_id FROM entries WHERE id = ' . $postId)->fetchColumn();
        $this->assertSame($mediaId, (int) $coverId);
    }

    public function testFailedCsrfDoesNotDeleteMedia(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("INSERT INTO media (disk, path, mime, width, height, bytes, alt, created_at)
                    VALUES ('local', 'uploads/2026/12/csrf-guard.webp', 'image/webp', 10, 10, 10, 'CSRF', NOW())");
        $mediaId = (int) $pdo->lastInsertId();

        $result = $this->client->request('/admin/media/delete', [
            'csrf' => 'forged-token',
            'id' => (string) $mediaId,
        ], false);

        $this->assertSame(302, $result['status']);
        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM media WHERE id = ' . $mediaId)->fetchColumn());
    }

    public function testMarkdownExportReturnsDocument(): void
    {
        $postId = $this->createPost(['title' => 'Экспорт в Markdown', 'slug' => 'eksport-markdown']);

        $response = $this->client->get('/admin/entries/' . $postId . '/markdown');

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('title: "Экспорт в Markdown"', $response['body']);
        $this->assertStringContainsString('# Экспорт в Markdown', $response['body']);
        $this->assertStringContainsString('Текущий текст', $response['body']);
        $this->assertStringNotContainsString('hl-debugpan', $response['body']);
    }

    /** Контактная форма: сообщение сохраняется и админ получает уведомление на сайте. */
    public function testContactFormStoresMessageAndNotifiesAdmin(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("DELETE FROM contact_messages");
        $pdo->exec("DELETE FROM notifications WHERE type = 'contact.message'");

        $guest = new TestClient(self::$app);
        $page = $guest->get('/contact')['body'];
        $this->assertStringContainsString('name="contact_started"', $page);
        $this->assertStringContainsString('name="website"', $page);

        $guest->request('/contact', [
            'name' => 'Читатель',
            'email' => 'reader@example.com',
            'subject' => 'Вопрос по движку',
            'message' => 'Здравствуйте! Подскажите, как включить webmention на сайте?',
            'contact_started' => (string) (time() - 30),
            'website' => '',
            'csrf' => $guest->csrfCookie(),
        ], false);

        $row = $pdo->query('SELECT name, email, subject, message, is_read FROM contact_messages')->fetchAll();
        $this->assertCount(1, $row);
        $this->assertSame('Читатель', $row[0]['name']);
        $this->assertSame('reader@example.com', $row[0]['email']);
        $this->assertStringContainsString('webmention', (string) $row[0]['message']);
        $this->assertSame(0, (int) $row[0]['is_read']);

        $notified = (int) $pdo->query(
            "SELECT COUNT(*) FROM notifications WHERE user_id = 1 AND type = 'contact.message'"
        )->fetchColumn();
        $this->assertSame(1, $notified);

        // Админка показывает сообщение и умеет отмечать прочитанным.
        $admin = $this->client->get('/admin/messages')['body'];
        $this->assertStringContainsString('Вопрос по движку', $admin);

        $id = (int) $pdo->query('SELECT id FROM contact_messages LIMIT 1')->fetchColumn();
        $this->client->request('/admin/messages/read', [
            'csrf' => $this->client->csrf($admin),
            'id' => (string) $id,
        ], false);

        $this->assertSame(1, (int) $pdo->query('SELECT is_read FROM contact_messages WHERE id = ' . $id)->fetchColumn());
    }

    /** Ловушка в контактной форме: бот получает «успех», но сообщение не сохраняется. */
    public function testContactFormHoneypotIsSilent(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec('DELETE FROM contact_messages');

        $guest = new TestClient(self::$app);
        $guest->get('/contact');

        $result = $guest->request('/contact', [
            'name' => 'Bot',
            'email' => 'bot@example.com',
            'subject' => 'Casino',
            'message' => 'Best offers here, visit our site right now!',
            'contact_started' => (string) (time() - 30),
            'website' => 'http://spam.example',
            'csrf' => $guest->csrfCookie(),
        ], false);

        $this->assertSame(302, $result['status']);
        $this->assertStringContainsString('sent=1', $result['location']);
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM contact_messages')->fetchColumn());
    }

    /**
     * Ошибки контактной формы передаются в адресе, а не через flash:
     * страница кэшируется для гостей, и сообщение из сессии до них не доходило.
     */
    public function testContactErrorIsShownFromQueryString(): void
    {
        $guest = new TestClient(self::$app);

        $withError = $guest->get('/contact?error=captcha')['body'];
        $this->assertStringContainsString('не робот', $withError);

        $clean = $guest->get('/contact')['body'];
        $this->assertStringNotContainsString('не робот', $clean);

        $unknown = $guest->get('/contact?error=nonsense')['body'];
        $this->assertStringNotContainsString('не робот', $unknown);
    }
    /** Страница подписки перечисляет ленты и не обещает писем. */
    public function testSubscribePageListsFeeds(): void
    {
        $body = $this->client->get('/subscribe')['body'];

        $this->assertStringContainsString('/feed.json', $body);
        $this->assertStringContainsString('RSS 2.0', $body);
        $this->assertStringContainsString('rel="alternate"', $this->client->get('/')['body']);
    }

    /** «Похожие записи»: общая категория важнее тега, список добирается до трёх. */
    public function testRelatedPostsPreferCategoryOverTag(): void
    {
        $pdo = self::$app->pdo();

        $main = $this->createPost(['title' => 'Главный пост', 'slug' => 'rel-main-' . bin2hex(random_bytes(2))]);
        $byCategory = $this->createPost(['title' => 'Сосед по категории', 'slug' => 'rel-cat-' . bin2hex(random_bytes(2))]);
        $byTag = $this->createPost(['title' => 'Сосед по тегу', 'slug' => 'rel-tag-' . bin2hex(random_bytes(2))]);

        $suffix = bin2hex(random_bytes(3));
        $pdo->prepare("INSERT INTO taxonomies (taxonomy, name, slug) VALUES ('category', 'Тестовая категория', ?)")
            ->execute(['test-cat-' . $suffix]);
        $category = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO taxonomies (taxonomy, name, slug) VALUES ('tag', 'Тестовый тег', ?)")
            ->execute(['test-tag-' . $suffix]);
        $tag = (int) $pdo->lastInsertId();

        $link = $pdo->prepare('INSERT IGNORE INTO term_relationships (entry_id, taxonomy_id) VALUES (?, ?)');
        $link->execute([$main, $category]);
        $link->execute([$byCategory, $category]);
        $link->execute([$main, $tag]);
        $link->execute([$byTag, $tag]);

        $slug = (string) $pdo->query('SELECT slug FROM entries WHERE id = ' . $main)->fetchColumn();
        $body = $this->client->get('/' . $slug)['body'];

        $posCategory = mb_strpos($body, 'Сосед по категории');
        $posTag = mb_strpos($body, 'Сосед по тегу');
        $this->assertNotFalse($posCategory, 'пост из той же категории должен быть в блоке');
        $this->assertNotFalse($posTag, 'пост с общим тегом должен быть в блоке');
        $this->assertLessThan($posTag, $posCategory, 'категория весит больше тега');
    }

    /** Листинги: meta description берётся из термина, а не из общего описания сайта. */
    public function testListingPagesUseOwnMetaDescriptions(): void
    {
        $pdo = self::$app->pdo();
        $suffix = bin2hex(random_bytes(3));

        $pdo->prepare("INSERT INTO taxonomies (taxonomy, name, slug, description) VALUES ('category', 'SEO-категория', ?, 'Описание категории для мета-тега')")
            ->execute(['seo-cat-' . $suffix]);
        $categoryId = (int) $pdo->lastInsertId();

        $pdo->prepare("INSERT INTO taxonomies (taxonomy, name, slug, description) VALUES ('tag', 'SEO-тег', ?, '')")
            ->execute(['seo-tag-' . $suffix]);
        $tagId = (int) $pdo->lastInsertId();

        $first = $this->createPost(['title' => 'Запись SEO 1', 'slug' => 'seo-one-' . $suffix]);
        $second = $this->createPost(['title' => 'Запись SEO 2', 'slug' => 'seo-two-' . $suffix]);

        $link = $pdo->prepare('INSERT IGNORE INTO term_relationships (entry_id, taxonomy_id) VALUES (?, ?)');
        $link->execute([$first, $categoryId]);
        $link->execute([$first, $tagId]);
        $link->execute([$second, $categoryId]);
        $link->execute([$second, $tagId]);

        // Категория со своим описанием.
        $category = $this->client->get('/category/seo-cat-' . $suffix)['body'];
        $this->assertStringContainsString(
            '<meta name="description" content="Описание категории для мета-тега">',
            $category
        );
        $this->assertStringContainsString('<title>SEO-категория — категория —', $category);

        // Тег без описания — собираем из названия и количества.
        $tag = $this->client->get('/tag/seo-tag-' . $suffix)['body'];
        $this->assertStringContainsString('SEO-тег', $tag);
        $this->assertStringContainsString('Записей', $tag);

        // Общее описание сайта на листингах больше не используется.
        $default = (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'seo.description_default'")->fetchColumn();
        if ($default !== '') {
            $this->assertStringNotContainsString($default, $category);
            $this->assertStringNotContainsString($default, $tag);
        }

        // Архив тоже получает своё описание.
        $archive = $this->client->get('/archive')['body'];
        $this->assertStringContainsString('Архив блога по месяцам', $archive);

        // Вторая страница листинга не дублирует первую.
        $previous = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'site.posts_per_page'")->fetchColumn();
        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('site.posts_per_page', '1')
            ON DUPLICATE KEY UPDATE setting_value = '1'");

        try {
            $pageTwo = $this->client->get('/category/seo-cat-' . $suffix . '?page=2')['body'];
            $this->assertStringContainsString('страница 2', $pageTwo);
            $this->assertStringContainsString('Страница 2', $pageTwo);
        } finally {
            if ($previous === false || $previous === null) {
                $pdo->exec("DELETE FROM settings WHERE setting_key = 'site.posts_per_page'");
            } else {
                $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'site.posts_per_page'")
                    ->execute([(string) $previous]);
            }
        }
    }

    /** SEO-поля термина из админки перекрывают автоматические title и description. */
    public function testCategorySeoFieldsOverrideListingMeta(): void
    {
        $suffix = bin2hex(random_bytes(3));
        $slug = 'seo-fields-' . $suffix;

        $createPage = $this->client->get('/admin/categories/create')['body'];
        $this->assertStringContainsString('name="seo_title"', $createPage);
        $this->assertStringContainsString('name="seo_description"', $createPage);

        $this->client->request('/admin/categories', [
            'csrf' => $this->client->csrf($createPage),
            'name' => 'SEO-поля',
            'slug' => $slug,
            'description' => 'Обычное описание категории',
            'seo_title' => 'Своё SEO-название категории',
            'seo_description' => 'Своё SEO-описание для выдачи.',
        ], false);

        $pdo = self::$app->pdo();
        $row = $pdo->query("SELECT id, description, seo_title, seo_description FROM taxonomies WHERE slug = " . $pdo->quote($slug))->fetchAll();
        $this->assertCount(1, $row, 'категория должна создаться');
        $this->assertSame('Обычное описание категории', $row[0]['description']);
        $this->assertSame('Своё SEO-название категории', $row[0]['seo_title']);
        $this->assertSame('Своё SEO-описание для выдачи.', $row[0]['seo_description']);

        $page = $this->client->get('/category/' . $slug)['body'];
        $this->assertStringContainsString('<title>Своё SEO-название категории —', $page);
        $this->assertStringContainsString('<meta name="description" content="Своё SEO-описание для выдачи.">', $page);
        // Обычное описание остаётся в тексте страницы, но не в meta.
        $this->assertStringContainsString('<p class="intro">Обычное описание категории</p>', $page);

        // Пустые SEO-поля — возврат к автоматике из обычного описания.
        $id = (int) $row[0]['id'];
        $editPage = $this->client->get('/admin/categories/' . $id . '/edit')['body'];
        $this->assertStringContainsString('Своё SEO-название категории', $editPage);

        $this->client->request('/admin/categories/' . $id, [
            'csrf' => $this->client->csrf($editPage),
            'name' => 'SEO-поля',
            'slug' => $slug,
            'description' => 'Обычное описание категории',
            'seo_title' => '',
            'seo_description' => '',
        ], false);

        $cleared = $pdo->query("SELECT seo_title, seo_description FROM taxonomies WHERE id = " . $id)->fetchAll();
        $this->assertNull($cleared[0]['seo_title']);
        $this->assertNull($cleared[0]['seo_description']);

        $page = $this->client->get('/category/' . $slug)['body'];
        $this->assertStringContainsString('<title>SEO-поля — категория —', $page);
        $this->assertStringContainsString('content="Обычное описание категории"', $page);
    }

    /** JSON-LD листинга: CollectionPage, ItemList и BreadcrumbList. */
    public function testListingJsonLdHasCollectionAndBreadcrumbs(): void
    {
        $pdo = self::$app->pdo();
        $suffix = bin2hex(random_bytes(3));
        $slug = 'jsonld-cat-' . $suffix;

        $pdo->prepare("INSERT INTO taxonomies (taxonomy, name, slug, description) VALUES ('category', 'JSON-LD категория', ?, 'Описание для разметки')")
            ->execute([$slug]);
        $categoryId = (int) $pdo->lastInsertId();

        $postId = $this->createPost(['title' => 'Запись в JSON-LD', 'slug' => 'jsonld-post-' . $suffix]);
        $pdo->prepare('INSERT IGNORE INTO term_relationships (entry_id, taxonomy_id) VALUES (?, ?)')
            ->execute([$postId, $categoryId]);

        $html = $this->client->get('/category/' . $slug)['body'];
        preg_match('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $matches);
        $this->assertArrayHasKey(1, $matches, 'на странице должен быть JSON-LD');

        $data = json_decode($matches[1], true);
        $this->assertIsArray($data, 'JSON-LD должен быть валидным JSON');

        $byType = [];
        foreach ($data['@graph'] as $node) {
            $byType[$node['@type']] = $node;
        }

        $this->assertArrayHasKey('CollectionPage', $byType);
        $page = $byType['CollectionPage'];
        $this->assertSame('JSON-LD категория — категория', $page['name'] ?? null);

        // Коллекция ссылается на отдельный узел ItemList в графе.
        $this->assertArrayHasKey('ItemList', $byType);
        $list = $byType['ItemList'];
        $this->assertSame($page['mainEntity']['@id'], $list['@id']);
        $this->assertSame(1, $list['numberOfItems']);
        $this->assertSame('Запись в JSON-LD', $list['itemListElement'][0]['name']);
        $this->assertSame(1, $list['itemListElement'][0]['position']);

        $this->assertArrayHasKey('BreadcrumbList', $byType);
        $crumbs = $byType['BreadcrumbList']['itemListElement'];
        $this->assertCount(3, $crumbs);
        $this->assertSame(['Главная', 'Категории', 'JSON-LD категория'], array_column($crumbs, 'name'));
        $this->assertSame([1, 2, 3], array_column($crumbs, 'position'));

        // Архив за месяц тоже размечен как коллекция.
        $month = date('Y') . '/' . (int) date('n');
        $archive = $this->client->get('/archive/' . $month)['body'];
        $this->assertStringContainsString('"@type":"CollectionPage"', $archive);
    }

    /** Тонкие теги и пустые категории: noindex, follow и отсутствие в sitemap. */
    public function testThinListingsAreNoindexAndOutOfSitemap(): void
    {
        $pdo = self::$app->pdo();
        $suffix = bin2hex(random_bytes(3));

        // Тег с одной записью — ниже порога индексации (по умолчанию 3).
        $pdo->prepare("INSERT INTO taxonomies (taxonomy, name, slug) VALUES ('tag', 'Тонкий тег', ?)")
            ->execute(['thin-tag-' . $suffix]);
        $tagId = (int) $pdo->lastInsertId();

        // Категория без записей.
        $pdo->prepare("INSERT INTO taxonomies (taxonomy, name, slug) VALUES ('category', 'Пустая категория', ?)")
            ->execute(['empty-cat-' . $suffix]);
        $categoryId = (int) $pdo->lastInsertId();

        $postId = $this->createPost(['title' => 'Единственная запись тега', 'slug' => 'thin-post-' . $suffix]);
        $pdo->prepare('INSERT IGNORE INTO term_relationships (entry_id, taxonomy_id) VALUES (?, ?)')
            ->execute([$postId, $tagId]);

        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('seo.tags_min_posts', '3')
            ON DUPLICATE KEY UPDATE setting_value = '3'");

        $tagPage = $this->client->get('/tag/thin-tag-' . $suffix)['body'];
        $this->assertStringContainsString('<meta name="robots" content="noindex, follow">', $tagPage);

        $categoryPage = $this->client->get('/category/empty-cat-' . $suffix)['body'];
        $this->assertStringContainsString('<meta name="robots" content="noindex, follow">', $categoryPage);

        // Обычная категория с записями индексируется.
        $pdo->prepare('INSERT IGNORE INTO term_relationships (entry_id, taxonomy_id) VALUES (?, ?)')
            ->execute([$postId, $categoryId]);
        $filled = $this->client->get('/category/empty-cat-' . $suffix)['body'];
        $this->assertStringNotContainsString('name="robots"', $filled);

        $sitemap = $this->client->get('/sitemap.xml')['body'];
        $this->assertStringNotContainsString('/tag/thin-tag-' . $suffix, $sitemap);
        $this->assertStringContainsString('/category/empty-cat-' . $suffix, $sitemap, 'категория с записью должна быть в карте');
        $this->assertStringContainsString('<lastmod>', $sitemap);

        // Порог 0 — индексируем все теги.
        $pdo->exec("UPDATE settings SET setting_value = '0' WHERE setting_key = 'seo.tags_min_posts'");
        $tagPage = $this->client->get('/tag/thin-tag-' . $suffix)['body'];
        $this->assertStringNotContainsString('name="robots"', $tagPage);

        $pdo->exec("UPDATE settings SET setting_value = '3' WHERE setting_key = 'seo.tags_min_posts'");
    }

    /** Галочка «в sitemap» у записи: без неё ни карты, ни индекса. */
    public function testPostSitemapFlagControlsIndexing(): void
    {
        $suffix = bin2hex(random_bytes(3));
        $hiddenSlug = 'no-sitemap-' . $suffix;
        $shownSlug = 'in-sitemap-' . $suffix;

        $this->createPost(['title' => 'Скрытая из карты', 'slug' => $hiddenSlug, 'in_sitemap' => 0]);
        $this->createPost(['title' => 'Видимая в карте', 'slug' => $shownSlug, 'in_sitemap' => 1]);

        $sitemap = $this->client->get('/sitemap.xml')['body'];
        $this->assertStringNotContainsString('/' . $hiddenSlug, $sitemap);
        $this->assertStringContainsString('/' . $shownSlug, $sitemap);

        $hidden = $this->client->get('/' . $hiddenSlug)['body'];
        $this->assertStringContainsString('<meta name="robots" content="noindex, follow">', $hidden);

        $shown = $this->client->get('/' . $shownSlug)['body'];
        $this->assertStringNotContainsString('name="robots"', $shown);
    }

    /** Страница автора: своё описание и разметка ProfilePage. */
    public function testAuthorPageHasOwnSeoAndProfileSchema(): void
    {
        $pdo = self::$app->pdo();
        $username = (string) $pdo->query('SELECT username FROM users WHERE id = 1')->fetchColumn();

        $page = $this->client->get('/author/' . $username)['body'];

        $this->assertStringContainsString('<meta name="description" content="Записи автора ' . $username, $page);
        $this->assertStringContainsString('Опубликовано материалов:', $page);
        $this->assertStringContainsString('"@type":"ProfilePage"', $page);
        $this->assertStringContainsString('"@type":"Person"', $page);
        $this->assertStringContainsString('"name":"' . $username . '"', $page);

        // Крошки на странице автора.
        preg_match('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $page, $matches);
        $data = json_decode($matches[1], true);
        $this->assertIsArray($data);

        $crumbs = null;
        foreach ($data['@graph'] as $node) {
            if (($node['@type'] ?? '') === 'BreadcrumbList') {
                $crumbs = $node['itemListElement'];
            }
        }

        $this->assertNotNull($crumbs);
        $this->assertSame(['Главная', $username], array_column($crumbs, 'name'));
    }

    /** Служебные страницы получают своё описание вместо общего. */
    public function testServicePagesHaveOwnDescriptions(): void
    {
        $contact = $this->client->get('/contact')['body'];
        $this->assertStringContainsString('Связаться с автором блога', $contact);

        $subscribe = $this->client->get('/subscribe')['body'];
        $this->assertStringContainsString('Подписка на новые записи блога без писем', $subscribe);

        $default = (string) self::$app->pdo()
            ->query("SELECT setting_value FROM settings WHERE setting_key = 'seo.description_default'")
            ->fetchColumn();

        if ($default !== '') {
            $this->assertStringNotContainsString($default, $contact);
            $this->assertStringNotContainsString($default, $subscribe);
        }
    }

    /** Переход по ссылке уведомления отмечает его прочитанным. */
    public function testNotificationLinkMarksItRead(): void
    {
        $pdo = self::$app->pdo();
        $pdo->prepare("INSERT INTO notifications (user_id, type, url, data_json, created_at)
            VALUES (1, 'comment.reply', '/vtoraya-zapis#comment-7', '{}', NOW())")
            ->execute();
        $id = (int) $pdo->lastInsertId();

        $home = $this->client->get('/')['body'];
        $this->assertStringContainsString('/notifications/open/' . $id, $home);

        $result = $this->client->request('/notifications/open/' . $id, null, false);
        $this->assertSame(302, $result['status']);
        $this->assertStringContainsString('/vtoraya-zapis#comment-7', $result['location']);
        $this->assertNotNull(
            $pdo->query('SELECT read_at FROM notifications WHERE id = ' . $id)->fetchColumn(),
            'уведомление должно стать прочитанным'
        );

        // Чужое или несуществующее уведомление — просто на список.
        $missing = $this->client->request('/notifications/open/999999', null, false);
        $this->assertSame(302, $missing['status']);
        $this->assertStringContainsString('/notifications', $missing['location']);

        // Внешний адрес не превращается в открытый редирект.
        $pdo->prepare("INSERT INTO notifications (user_id, type, url, data_json, created_at)
            VALUES (1, 'comment.reply', 'https://evil.example/x', '{}', NOW())")
            ->execute();
        $evilId = (int) $pdo->lastInsertId();

        $evil = $this->client->request('/notifications/open/' . $evilId, null, false);
        $this->assertStringContainsString('/notifications', $evil['location']);
        $this->assertStringNotContainsString('evil.example', $evil['location']);
    }

    /** Пояс MySQL-сессии совпадает с поясом приложения: NOW() и date() согласованы. */
    public function testDatabaseTimezoneMatchesApplication(): void
    {
        $pdo = self::$app->pdo();
        $session = (string) $pdo->query('SELECT @@session.time_zone')->fetchColumn();

        $this->assertSame(\App\Services\Db\DbTimeZone::offset(self::$app->timezone()), $session);

        $zone = new DateTimeZone(self::$app->timezone());
        $dbNow = new DateTimeImmutable((string) $pdo->query('SELECT NOW()')->fetchColumn(), $zone);
        $appNow = new DateTimeImmutable('now', $zone);

        $this->assertLessThan(120, abs($dbNow->getTimestamp() - $appNow->getTimestamp()));
    }

    /** Заголовки ответа: версия PHP не раскрывается, COOP/CORP включены. */
    public function testSecurityHeadersHideVersion(): void
    {
        $headers = $this->client->get('/')['headers'];

        $this->assertArrayNotHasKey('x-powered-by', $headers);
        $this->assertSame('same-origin', $headers['cross-origin-opener-policy'] ?? '');
        $this->assertSame('same-origin', $headers['cross-origin-resource-policy'] ?? '');
    }

    /** Устаревшая стоимость хеша обновляется при входе. */
    public function testLoginRehashesOutdatedPassword(): void
    {
        $pdo = self::$app->pdo();
        $email = self::$app->email;
        $weak = password_hash(self::$app->password, PASSWORD_BCRYPT, ['cost' => 4]);
        $pdo->prepare('UPDATE `users` SET `password` = ? WHERE `email` = ?')->execute([$weak, $email]);

        (new TestClient(self::$app))->login();

        $hash = (string) $pdo->query(
            "SELECT `password` FROM `users` WHERE `email` = " . $pdo->quote($email)
        )->fetchColumn();

        $this->assertNotSame($weak, $hash);
        $this->assertTrue(password_verify(self::$app->password, $hash));
        $this->assertFalse(password_needs_rehash($hash, PASSWORD_DEFAULT));
    }

    /** SEO-поля статической страницы: сохраняются и попадают в head. */
    public function testPageSeoFieldsFromAdmin(): void
    {
        $suffix = bin2hex(random_bytes(3));
        $slug = 'about-seo-' . $suffix;

        $create = $this->client->get('/admin/pages/create')['body'];
        $this->assertStringContainsString('name="seo_title"', $create);
        $this->assertStringContainsString('name="seo_description"', $create);

        $this->client->request('/admin/pages', [
            'csrf' => $this->client->csrf($create),
            'title' => 'О проекте',
            'slug' => $slug,
            'status' => 'published',
            'in_sitemap' => '1',
            'seo_title' => 'О проекте — своё название',
            'seo_description' => 'Коротко о том, зачем этот блог существует.',
        ], false);

        $pdo = self::$app->pdo();
        $row = $pdo->query("SELECT id, seo_title, seo_description FROM entries WHERE slug = " . $pdo->quote($slug))->fetchAll();
        $this->assertCount(1, $row, 'страница должна создаться');
        $this->assertSame('О проекте — своё название', $row[0]['seo_title']);

        $page = $this->client->get('/' . $slug)['body'];
        $this->assertStringContainsString('<title>О проекте — своё название —', $page);
        $this->assertStringContainsString('content="Коротко о том, зачем этот блог существует."', $page);

        // Снятая галочка «в sitemap» убирает страницу из индекса.
        $id = (int) $row[0]['id'];
        $edit = $this->client->get('/admin/pages/' . $id . '/edit')['body'];
        $this->client->request('/admin/pages/' . $id, [
            'csrf' => $this->client->csrf($edit),
            'title' => 'О проекте',
            'slug' => $slug,
            'status' => 'published',
            'seo_title' => 'О проекте — своё название',
            'seo_description' => 'Коротко о том, зачем этот блог существует.',
        ], false);

        $hidden = $this->client->get('/' . $slug)['body'];
        $this->assertStringContainsString('name="robots" content="noindex, follow"', $hidden);
    }

    /** Создание поста через форму: запись и связи сохраняются в одной транзакции. */
    public function testCreatePostCommitsAtomically(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("DELETE FROM entries WHERE slug = 'it-transaction-post'");

        $create = $this->client->get('/admin/entries/create');
        $this->assertSame(200, $create['status']);

        $result = $this->client->request('/admin/entries', [
            'csrf' => $this->client->csrf($create['body']),
            'title' => 'Транзакционный пост',
            'slug' => 'it-transaction-post',
            'status' => 'draft',
            'excerpt' => '',
            'content_json' => '{"blocks":[{"type":"paragraph","data":{"text":"Текст"}}]}',
            'tags' => '',
            'category_id' => '',
            'cover_id' => '',
        ], false);

        $this->assertSame(302, $result['status']);
        $this->assertMatchesRegularExpression('#/admin/entries/\d+/edit$#', $result['location']);

        $row = $pdo->query("SELECT id, title, status FROM entries WHERE slug = 'it-transaction-post'")->fetch();
        $this->assertNotFalse($row, 'Пост должен сохраниться после COMMIT');
        $this->assertSame('draft', $row['status']);

        $pdo->exec("DELETE FROM entries WHERE slug = 'it-transaction-post'");
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createPost(array $overrides = []): int
    {
        $pdo = self::$app->pdo();

        $data = array_merge([
            'type' => 'post',
            'status' => 'published',
            'title' => 'Тестовая запись',
            'slug' => 'test-post-' . bin2hex(random_bytes(2)),
            'content_json' => json_encode(['time' => 0, 'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Текущий текст']]]], JSON_UNESCAPED_UNICODE),
            'author_id' => 1,
            'in_sitemap' => 1,
            'published_at' => date('Y-m-d H:i:s', time() - 60),
        ], $overrides);

        $columns = array_keys($data);
        $placeholders = implode(',', array_fill(0, count($columns), '?'));
        $statement = $pdo->prepare(
            'INSERT INTO entries (`' . implode('`,`', $columns) . '`, created_at, updated_at) VALUES (' . $placeholders . ', NOW(), NOW())'
        );
        $statement->execute(array_values($data));

        return (int) $pdo->lastInsertId();
    }

    /** Дополнительное поле профиля: добавление в админке, сохранение и вывод у автора. */
    public function testProfileFieldsFlow(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("DELETE FROM settings WHERE setting_key = 'profile.fields'");
        $pdo->exec("DELETE FROM user_meta WHERE meta_key = 'telegram'");

        $page = $this->client->get('/admin/users/profile-fields');
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('Встроенные поля пользователя', $page['body']);
        $this->assertStringContainsString('<code>username</code>', $page['body']);
        $this->assertStringContainsString('<code>about</code>', $page['body']);

        $save = $this->client->request('/admin/users/profile-fields', [
            'csrf' => $this->client->csrf($page['body']),
            'key' => 'telegram',
            'label' => 'Telegram',
            'type' => 'url',
            'options' => '',
            'public' => '1',
        ], false);
        $this->assertSame(302, $save['status']);

        $raw = (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'profile.fields'")->fetchColumn();
        $this->assertStringContainsString('telegram', $raw);

        $account = $this->client->get('/account');
        $this->assertSame(200, $account['status']);
        $this->assertStringContainsString('name="profile[telegram]"', $account['body']);

        $admin = $pdo->query("SELECT id, username, email FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetch();
        $this->assertIsArray($admin);

        $update = $this->client->request('/account/profile', [
            'csrf' => $this->client->csrf($account['body']),
            'username' => (string) $admin['username'],
            'email' => (string) $admin['email'],
            'about' => '',
            'notify_replies' => '1',
            'notify_activity' => '1',
            'profile' => ['telegram' => 'https://t.me/itblog'],
        ], false);
        $this->assertSame(302, $update['status']);

        $value = (string) $pdo->query(
            "SELECT meta_value FROM user_meta WHERE user_id = " . (int) $admin['id'] . " AND meta_key = 'telegram'"
        )->fetchColumn();
        $this->assertSame('https://t.me/itblog', $value);

        $author = $this->client->get('/author/' . rawurlencode((string) $admin['username']));
        $this->assertSame(200, $author['status']);
        $this->assertStringContainsString('https://t.me/itblog', $author['body']);

        $pdo->exec("DELETE FROM user_meta WHERE meta_key = 'telegram'");
        $pdo->exec("DELETE FROM settings WHERE setting_key = 'profile.fields'");
    }

    /** Ключ встроенного поля users нельзя занять дополнительным. */
    public function testProfileFieldReservedKeyRejected(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("DELETE FROM settings WHERE setting_key = 'profile.fields'");

        $page = $this->client->get('/admin/users/profile-fields');
        $this->assertSame(200, $page['status']);

        $save = $this->client->request('/admin/users/profile-fields', [
            'csrf' => $this->client->csrf($page['body']),
            'key' => 'about',
            'label' => 'О себе',
            'type' => 'text',
            'options' => '',
        ], false);
        $this->assertSame(302, $save['status']);

        $after = $this->client->get('/admin/users/profile-fields');
        $this->assertStringContainsString('Ключ занят встроенным полем пользователя.', $after['body']);

        $raw = (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'profile.fields'")->fetchColumn();
        $this->assertStringNotContainsString('"about"', $raw);

        $pdo->exec("DELETE FROM settings WHERE setting_key = 'profile.fields'");
    }

    /** Импорт сохраняет корзину и переносит пункты меню. */
    public function testImportKeepsDeletedPostsAndMenu(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("DELETE FROM entries WHERE slug = 'imported-deleted-post'");
        $pdo->exec("DELETE FROM menu_items WHERE url = '/imported-menu-item'");

        $export = [
            'meta' => ['format' => ContentImport::FORMAT, 'format_version' => 1],
            'posts' => [[
                'id' => 1,
                'type' => 'post',
                'status' => 'published',
                'title' => 'Импортированная удалённая запись',
                'slug' => 'imported-deleted-post',
                'excerpt' => '',
                'content_json' => null,
                'price' => 0,
                'currency' => 'RUB',
                'created_at' => '2026-01-01 10:00:00',
                'updated_at' => '2026-01-01 10:00:00',
                'deleted_at' => '2026-01-02 10:00:00',
            ]],
            'menu' => [[
                'menu' => 'main',
                'label' => 'Пункт из импорта',
                'url' => '/imported-menu-item',
                'target' => '_self',
                'sort_order' => 50,
                'is_active' => 1,
            ]],
        ];

        $page = $this->client->get('/admin/import');
        $this->assertSame(200, $page['status']);

        $result = $this->client->postMultipart('/admin/import/export', [
            'csrf' => $this->client->csrf($page['body']),
        ], [
            'export_file' => [
                'name' => 'export.json',
                'type' => 'application/json',
                'content' => (string) json_encode($export, JSON_UNESCAPED_UNICODE),
            ],
        ]);

        $this->assertSame(302, $result['status'], $result['body']);

        $post = $pdo->query("SELECT status, deleted_at FROM entries WHERE slug = 'imported-deleted-post'")->fetch();
        $this->assertNotFalse($post);
        $this->assertSame('published', $post['status']);
        $this->assertNotNull($post['deleted_at']);

        $menu = $pdo->query("SELECT COUNT(*) FROM menu_items WHERE url = '/imported-menu-item'")->fetchColumn();
        $this->assertSame(1, (int) $menu);

        // Публичная выдача удалённую запись не отдаёт.
        $this->assertSame(404, $this->client->get('/imported-deleted-post')['status']);

        $pdo->exec("DELETE FROM entries WHERE slug = 'imported-deleted-post'");
        $pdo->exec("DELETE FROM menu_items WHERE url = '/imported-menu-item'");
    }

    /** Импорт переносит видимость, а парольные и неизвестные режимы оставляет черновиками. */
    public function testImportPreservesVisibilityAndDraftsProtectedPosts(): void
    {
        $pdo = self::$app->pdo();
        $slugs = [
            'import-vis-public', 'import-vis-private', 'import-vis-members', 'import-vis-unlisted',
            'import-vis-password', 'import-vis-unknown', 'import-vis-legacy',
        ];
        $in = implode(', ', array_map(static fn (string $slug): string => "'" . $slug . "'", $slugs));
        $pdo->exec("DELETE FROM entries WHERE slug IN ($in)");

        $base = [
            'type' => 'post',
            'status' => 'published',
            'title' => 'Импорт видимости',
            'excerpt' => '',
            'content_json' => null,
            'price' => 0,
            'currency' => 'RUB',
            'created_at' => '2026-01-01 10:00:00',
            'updated_at' => '2026-01-01 10:00:00',
        ];
        $export = [
            'meta' => ['format' => ContentImport::FORMAT, 'format_version' => 2],
            'posts' => [
                ['id' => 1, 'slug' => 'import-vis-public', 'visibility' => 'public'] + $base,
                ['id' => 2, 'slug' => 'import-vis-private', 'visibility' => 'private'] + $base,
                ['id' => 3, 'slug' => 'import-vis-members', 'visibility' => 'members'] + $base,
                ['id' => 4, 'slug' => 'import-vis-unlisted', 'visibility' => 'unlisted'] + $base,
                [
                    'id' => 5,
                    'slug' => 'import-vis-password',
                    'visibility' => 'password',
                    'password_hash' => '$2y$10$abcdefghijklmnopqrstuuuuuuuuuuuuuuuuuuuuuuuuuuuuu',
                ] + $base,
                ['id' => 6, 'slug' => 'import-vis-unknown', 'visibility' => 'secret'] + $base,
                ['id' => 7, 'slug' => 'import-vis-legacy'] + $base,
            ],
        ];

        $page = $this->client->get('/admin/import');
        $this->assertSame(200, $page['status']);

        $result = $this->client->postMultipart('/admin/import/export', [
            'csrf' => $this->client->csrf($page['body']),
        ], [
            'export_file' => [
                'name' => 'export.json',
                'type' => 'application/json',
                'content' => (string) json_encode($export, JSON_UNESCAPED_UNICODE),
            ],
        ]);
        $this->assertSame(302, $result['status'], $result['body']);

        $expected = [
            'import-vis-public' => ['public', 'published'],
            'import-vis-private' => ['private', 'published'],
            'import-vis-members' => ['members', 'published'],
            'import-vis-unlisted' => ['unlisted', 'published'],
            'import-vis-password' => ['password', 'draft'],
            'import-vis-unknown' => ['private', 'draft'],
            'import-vis-legacy' => ['public', 'published'],
        ];
        foreach ($expected as $slug => [$visibility, $status]) {
            $row = $pdo->query(
                "SELECT status, visibility, password_hash FROM entries WHERE slug = '" . $slug . "'"
            )->fetch();
            $this->assertNotFalse($row, $slug);
            $this->assertSame($status, $row['status'], $slug);
            $this->assertSame($visibility, $row['visibility'], $slug);
            $this->assertNull($row['password_hash'], $slug);
        }

        $notice = $this->client->get('/admin/import');
        $this->assertSame(200, $notice['status']);
        $this->assertStringContainsString('черновиками', $notice['body']);

        $pdo->exec("DELETE FROM entries WHERE slug IN ($in)");
    }

    /** Импорт переносит цену, валюту, язык и связывает переводы новой группой. */
    public function testImportRestoresPriceLocaleAndTranslationGroups(): void
    {
        $pdo = self::$app->pdo();
        $base = 'import-priced-' . bin2hex(random_bytes(3));
        $old = 'import-old-' . bin2hex(random_bytes(3));
        $bad = 'import-bad-' . bin2hex(random_bytes(3));
        $in = implode(', ', array_map(static fn (string $slug): string => "'" . $slug . "'", [$base, $old, $bad]));
        $pdo->exec("DELETE FROM entries WHERE slug IN ($in)");

        $common = [
            'type' => 'post',
            'status' => 'published',
            'excerpt' => '',
            'content_json' => null,
            'created_at' => '2026-01-01 10:00:00',
            'updated_at' => '2026-01-01 10:00:00',
        ];
        $export = [
            'meta' => ['format' => ContentImport::FORMAT, 'format_version' => 2],
            'posts' => [
                [
                    'id' => 1, 'slug' => $base, 'title' => 'Русская версия',
                    'locale' => 'ru', 'translation_group' => 'source-group',
                    'price' => 29900, 'currency' => 'USD',
                ] + $common,
                [
                    'id' => 2, 'slug' => $base, 'title' => 'English version',
                    'locale' => 'en', 'translation_group' => 'source-group',
                    'price' => 0, 'currency' => 'RUB',
                ] + $common,
                ['id' => 3, 'slug' => $old, 'title' => 'Старый архив'] + $common,
                [
                    'id' => 4, 'slug' => $bad, 'title' => 'Плохая цена',
                    'price' => -5, 'currency' => 'XYZ',
                ] + $common,
            ],
        ];

        $page = $this->client->get('/admin/import');
        $result = $this->client->postMultipart('/admin/import/export', [
            'csrf' => $this->client->csrf($page['body']),
        ], [
            'export_file' => [
                'name' => 'export.json',
                'type' => 'application/json',
                'content' => (string) json_encode($export, JSON_UNESCAPED_UNICODE),
            ],
        ]);
        $this->assertSame(302, $result['status'], $result['body']);

        $rows = $pdo->query(
            "SELECT id, title, locale, translation_group, price, currency, status FROM entries
             WHERE slug = '" . $base . "' ORDER BY id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(2, $rows);
        $this->assertSame('ru', $rows[0]['locale']);
        $this->assertSame('en', $rows[1]['locale']);
        $this->assertSame(29900, (int) $rows[0]['price']);
        $this->assertSame('USD', $rows[0]['currency']);
        $this->assertSame(0, (int) $rows[1]['price']);
        $this->assertSame('RUB', $rows[1]['currency']);
        $this->assertSame('published', $rows[0]['status']);
        $this->assertSame('published', $rows[1]['status']);
        $this->assertNotEmpty($rows[0]['translation_group']);
        $this->assertSame($rows[0]['translation_group'], $rows[1]['translation_group']);
        $this->assertNotSame('source-group', $rows[0]['translation_group']);

        foreach ([$old, $bad] as $slug) {
            $row = $pdo->query(
                "SELECT status, price, currency FROM entries WHERE slug = '" . $slug . "'"
            )->fetch(PDO::FETCH_ASSOC);
            $this->assertIsArray($row, $slug);
            $this->assertSame('draft', $row['status'], $slug);
            $this->assertSame(0, (int) $row['price'], $slug);
            $this->assertSame('RUB', $row['currency'], $slug);
        }

        $notice = $this->client->get('/admin/import');
        $this->assertSame(200, $notice['status']);
        $this->assertStringContainsString('черновиками', $notice['body']);

        $pdo->exec("DELETE FROM entries WHERE slug IN ($in)");
    }

    /** Смена пароля завершает сессии, открытые под прежним паролем. */
    public function testPasswordChangeRevokesOtherSessions(): void
    {
        $pdo = self::$app->pdo();
        $email = 'session-revoke@example.com';

        $pdo->exec("DELETE FROM users WHERE email = 'session-revoke@example.com'");
        $pdo->prepare(
            "INSERT INTO users (username, email, password, role, is_active, email_verified_at, created_at, updated_at)
             VALUES (?, ?, ?, 'user', 1, NOW(), NOW(), NOW())"
        )->execute(['session-revoke', $email, password_hash('FirstPass-2026!', PASSWORD_DEFAULT)]);

        $first = self::$app->client();
        $second = self::$app->client();
        $this->assertTrue($first->loginAs($email, 'FirstPass-2026!'));
        $this->assertTrue($second->loginAs($email, 'FirstPass-2026!'));

        $this->assertSame(200, $second->get('/account')['status']);

        $page = $first->get('/account');
        $changed = $first->post('/account/password', [
            'csrf' => $first->csrf($page['body']),
            'current_password' => 'FirstPass-2026!',
            'password' => 'SecondPass-2026!',
            'password_confirmation' => 'SecondPass-2026!',
        ]);
        $this->assertSame(200, $changed['status']);

        // Текущая сессия продолжает работать, вторая — нет.
        $this->assertSame(200, $first->get('/account')['status']);
        $this->assertSame(302, $second->request('/account', null, false)['status']);

        $pdo->exec("DELETE FROM users WHERE email = 'session-revoke@example.com'");
    }

    /** Схема: широкие колонки контента и уникальный логин. */
    public function testSchemaHasWideContentAndUniqueUsername(): void
    {
        $pdo = self::$app->pdo();

        foreach (['content_json', 'search_text'] as $column) {
            $info = $pdo->query("SHOW COLUMNS FROM entries LIKE '" . $column . "'")->fetch(PDO::FETCH_ASSOC);
            $this->assertIsArray($info);
            $this->assertSame('mediumtext', strtolower((string) $info['Type']));
        }

        $index = $pdo->query("SHOW INDEX FROM users WHERE Key_name = 'username'")->fetchAll();
        $this->assertNotEmpty($index);
        $this->assertSame(0, (int) $index[0]['Non_unique']);

        $failed = false;
        try {
            $pdo->exec("INSERT INTO users (username, email, password, role, is_active)
                        VALUES ('itadmin', 'dup-login@example.com', 'x', 'user', 0)");
        } catch (PDOException) {
            $failed = true;
        }
        $this->assertTrue($failed, 'Дубликат username должен отклоняться уникальным индексом.');
    }

    /** Мастер установки не создаёт второго администратора и проверяет секрет. */
    public function testInstallerProtectsAdminAndToken(): void
    {
        $installer = new \App\Services\Installer(self::$app->dir);

        // Отдельный процесс: автозагрузчик песочницы нельзя подключать
        // повторно в процессе PHPUnit (одинаковое имя класса Composer).
        $code = 'require ' . var_export(self::$app->dir . '/vendor/autoload.php', true) . ';'
            . '$r = (new \App\Services\Installer(' . var_export(self::$app->dir, true) . '))'
            . '->createAdmin("second@example.com", "secondadmin", "SecondPass-2026!", "Сайт");'
            . 'echo json_encode($r, JSON_UNESCAPED_UNICODE);';

        $process = proc_open(
            [PHP_BINARY, '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $second = json_decode($output, true);
        $this->assertIsArray($second, $output);
        $this->assertFalse($second['ok']);
        $this->assertStringContainsString('уже существует', (string) ($second['error'] ?? ''));

        $token = $installer->installToken();
        $this->assertNotSame('', $token);
        $this->assertTrue($installer->verifyInstallToken($token));
        $this->assertFalse($installer->verifyInstallToken('wrong-token'));
    }

    /** /healthz проверяет не только соединение, но и схему. */
    public function testHealthzReportsOk(): void
    {
        $response = $this->client->get('/healthz');
        $this->assertSame(200, $response['status'], $response['body']);

        $json = json_decode($response['body'], true);
        $this->assertIsArray($json);
        $this->assertSame('ok', $json['status'] ?? null);
    }

    /** Схема: черновик на (запись, редактор), версия записи и внешний ключ. */
    public function testSchemaHasVersionAutosaveKeyAndFk(): void
    {
        $pdo = self::$app->pdo();

        $version = $pdo->query("SHOW COLUMNS FROM entries LIKE 'version'")->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($version);

        $keys = $pdo->query('SHOW KEYS FROM entry_autosaves WHERE Key_name = "PRIMARY"')->fetchAll();
        $columns = array_map(static fn (array $row): string => (string) $row['Column_name'], $keys);
        sort($columns);
        $this->assertSame(['entry_id', 'user_id'], $columns);

        $fk = $pdo->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'entry_autosaves'
                              AND CONSTRAINT_NAME = 'entry_autosaves_entry_fk'")->fetchColumn();
        $this->assertNotFalse($fk);
    }

    /** Открытая вкладка со старой версией не затирает сохранённую запись; ревизия — в транзакции. */
    public function testPostVersionConflictKeepsContent(): void
    {
        $pdo = self::$app->pdo();
        $adminId = (int) $pdo->query("SELECT id FROM users WHERE email = '" . self::$app->email . "'")->fetchColumn();

        $pdo->exec("DELETE FROM entries WHERE slug = 'version-test-post'");
        $pdo->prepare(
            "INSERT INTO entries (type, status, title, slug, content_json, author_id, created_at, updated_at, version)
             VALUES ('post', 'draft', 'Версия 1', 'version-test-post', ?, ?, NOW(), NOW(), 1)"
        )->execute(['{"blocks":[]}', $adminId]);
        $postId = (int) $pdo->lastInsertId();

        $page = $this->client->get('/admin/entries/' . $postId . '/edit');
        $this->assertSame(200, $page['status']);
        $csrf = $this->client->csrf($page['body']);

        $saved = $this->client->post('/admin/entries/' . $postId, [
            'csrf' => $csrf,
            'version' => 1,
            'title' => 'Версия 2',
            'slug' => 'version-test-post',
            'status' => 'draft',
            'excerpt' => '',
            'content_json' => '{"time":0,"blocks":[{"type":"paragraph","data":{"text":"Текст"}}],"version":"1"}',
        ]);
        $this->assertSame(200, $saved['status']);

        $row = $pdo->query('SELECT title, version FROM entries WHERE id = ' . $postId)->fetch();
        $this->assertSame('Версия 2', $row['title']);
        $this->assertSame(2, (int) $row['version']);

        $revision = $pdo->query('SELECT reason FROM entry_revisions WHERE entry_id = ' . $postId . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
        $this->assertSame('save', $revision);

        // Вторая вкладка отправила устаревшую версию — сохранение отклонено.
        $stale = $this->client->post('/admin/entries/' . $postId, [
            'csrf' => $csrf,
            'version' => 1,
            'title' => 'Версия 3',
            'slug' => 'version-test-post',
            'status' => 'draft',
            'excerpt' => '',
            'content_json' => '{"time":0,"blocks":[{"type":"paragraph","data":{"text":"Устарело"}}],"version":"1"}',
        ]);
        $this->assertSame(200, $stale['status']);

        $row = $pdo->query('SELECT title, version FROM entries WHERE id = ' . $postId)->fetch();
        $this->assertSame('Версия 2', $row['title']);
        $this->assertSame(2, (int) $row['version']);

        $pdo->exec("DELETE FROM entries WHERE slug = 'version-test-post'");
    }

    /** Пустое поле редактора не меняет запись, а явная очистка сохраняет пустое тело. */
    public function testEditorEmptyResponseAndExplicitClear(): void
    {
        $pdo = self::$app->pdo();
        $admin = $pdo->query("SELECT id FROM users WHERE email = '" . self::$app->email . "'")->fetchColumn();
        $slug = 'editor-clear-' . bin2hex(random_bytes(3));
        $original = '{"time":0,"blocks":[{"type":"paragraph","data":{"text":"Исходный текст"}}]}';
        $pdo->prepare(
            "INSERT INTO entries (type, status, title, slug, content_json, author_id, created_at, updated_at, version)
             VALUES ('post', 'draft', 'Исходный заголовок', ?, ?, ?, NOW(), NOW(), 1)"
        )->execute([$slug, $original, $admin]);
        $postId = (int) $pdo->lastInsertId();

        try {
            $page = $this->client->get('/admin/entries/' . $postId . '/edit');
            $this->assertSame(200, $page['status']);
            $csrf = $this->client->csrf($page['body']);

            // Поле присутствует, но пустое — сбой сериализации, а не очистка.
            $blank = $this->client->post('/admin/entries/' . $postId, [
                'csrf' => $csrf,
                'version' => 1,
                'title' => 'Новый заголовок при сбое',
                'slug' => $slug,
                'status' => 'draft',
                'excerpt' => '',
                'content_json' => '',
            ]);
            $this->assertSame(200, $blank['status']);
            $this->assertStringContainsString('Не удалось получить содержимое редактора', $blank['body']);
            $row = $pdo->query('SELECT title, status, content_json, version FROM entries WHERE id = ' . $postId)->fetch();
            $this->assertSame('Исходный заголовок', (string) $row['title']);
            $this->assertSame('draft', (string) $row['status']);
            $this->assertSame($original, (string) $row['content_json']);
            $this->assertSame(1, (int) $row['version']);

            // Поле отсутствует — прежнее тело сохраняется, как в старой форме.
            $absent = $this->client->post('/admin/entries/' . $postId, [
                'csrf' => $csrf,
                'version' => 1,
                'title' => 'Заголовок без поля',
                'slug' => $slug,
                'status' => 'draft',
                'excerpt' => '',
            ]);
            $this->assertSame(200, $absent['status']);
            $row = $pdo->query('SELECT title, content_json, version FROM entries WHERE id = ' . $postId)->fetch();
            $this->assertSame('Заголовок без поля', (string) $row['title']);
            $this->assertSame($original, (string) $row['content_json']);
            $this->assertSame(2, (int) $row['version']);

            // Корректный пустой список блоков — осознанная очистка.
            $cleared = $this->client->post('/admin/entries/' . $postId, [
                'csrf' => $csrf,
                'version' => 2,
                'title' => 'Заголовок после очистки',
                'slug' => $slug,
                'status' => 'draft',
                'excerpt' => '',
                'content_json' => '{"time":1,"blocks":[]}',
            ]);
            $this->assertSame(200, $cleared['status']);
            $this->assertStringContainsString('Содержимое очищено', $cleared['body']);
            $this->assertStringNotContainsString('Исходный текст', $cleared['body']);
            $row = $pdo->query('SELECT title, content_json, version FROM entries WHERE id = ' . $postId)->fetch();
            $this->assertSame('Заголовок после очистки', (string) $row['title']);
            $this->assertNull($row['content_json']);
            $this->assertSame(3, (int) $row['version']);
        } finally {
            $pdo->exec('DELETE FROM entries WHERE id = ' . $postId);
        }
    }

    /** Создание записи фиксирует начальную ревизию. */
    public function testCreatedPostStartsWithRevision(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("DELETE FROM entries WHERE slug = 'created-revision-post'");

        $page = $this->client->get('/admin/entries/create');
        $csrf = $this->client->csrf($page['body']);

        $created = $this->client->request('/admin/entries', [
            'csrf' => $csrf,
            'title' => 'Созданная запись',
            'slug' => 'created-revision-post',
            'status' => 'draft',
            'excerpt' => '',
            'content_json' => '{"time":0,"blocks":[{"type":"paragraph","data":{"text":"Привет"}}],"version":"1"}',
        ], false);

        $this->assertSame(302, $created['status']);
        $this->assertMatchesRegularExpression('#^/admin/entries/(\d+)/edit$#', $created['location']);

        $newId = (int) preg_replace('#^/admin/entries/(\d+)/edit$#', '$1', $created['location']);
        $reason = $pdo->query('SELECT reason FROM entry_revisions WHERE entry_id = ' . $newId . ' ORDER BY id ASC LIMIT 1')->fetchColumn();
        $this->assertSame('create', $reason);

        $pdo->exec('DELETE FROM entries WHERE id = ' . $newId);
    }

    /** Канонический адрес автора — по никнейму; ID и формат @ редиректят на него. */
    public function testAuthorUrlRedirectsToUsername(): void
    {
        $pdo = self::$app->pdo();
        $admin = $pdo->query("SELECT id, username FROM users WHERE email = '" . self::$app->email . "'")->fetch();
        $this->assertIsArray($admin);
        $username = (string) $admin['username'];
        $canonical = '/author/' . rawurlencode($username);

        $page = $this->client->request($canonical, null, false);
        $this->assertSame(200, $page['status']);

        $old = $this->client->request('/author/' . (int) $admin['id'], null, false);
        $this->assertSame(301, $old['status']);
        $this->assertSame($canonical, $old['location']);

        $at = $this->client->request('/@' . rawurlencode($username), null, false);
        $this->assertSame(301, $at['status']);
        $this->assertSame($canonical, $at['location']);
    }

    /** Формат /@{ник} включается настройкой и становится каноническим. */
    public function testAuthorUrlFormatCanBeSwitchedToAt(): void
    {
        $pdo = self::$app->pdo();
        $admin = $pdo->query("SELECT id, username FROM users WHERE email = '" . self::$app->email . "'")->fetch();
        $this->assertIsArray($admin);
        $username = (string) $admin['username'];
        $original = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'seo.author_url_format'")->fetchColumn();
        $set = function (?string $value) use ($pdo): void {
            if ($value === null) {
                $pdo->exec("DELETE FROM settings WHERE setting_key = 'seo.author_url_format'");
            } else {
                $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('seo.author_url_format', ?)
                               ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$value]);
            }
            $this->clearCache();
        };

        try {
            $set('at');
            $atPath = '/@' . rawurlencode($username);
            $this->assertSame(200, $this->client->request($atPath, null, false)['status']);

            $legacy = $this->client->request('/author/' . rawurlencode($username), null, false);
            $this->assertSame(301, $legacy['status']);
            $this->assertSame($atPath, $legacy['location']);

            $id = $this->client->request('/author/' . (int) $admin['id'], null, false);
            $this->assertSame(301, $id['status']);
            $this->assertSame($atPath, $id['location']);
        } finally {
            $set($original === false ? null : (string) $original);
        }
    }

    /** Плагины включаются только явным списком. */
    public function testPluginsRequireExplicitEnabledList(): void
    {
        $pdo = self::$app->pdo();
        $original = (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'plugins.enabled'")->fetchColumn();

        $set = function (string $value) use ($pdo): void {
            $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('plugins.enabled', ?)
                           ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$value]);
            $this->clearCache();
        };

        $set('["footer-note"]');
        $this->assertStringContainsString('m-outro', $this->client->get('/')['body']);

        $set('[]');
        $this->assertStringNotContainsString('m-outro', $this->client->get('/')['body']);

        $pdo->exec("DELETE FROM settings WHERE setting_key = 'plugins.enabled'");
        $this->clearCache();
        $this->assertStringNotContainsString('m-outro', $this->client->get('/')['body']);

        $set($original);
    }

    /** Менеджер пользователей не может выдать права шире собственных. */
    public function testUserManagerCannotGrantMoreCapabilitiesThanOwn(): void
    {
        $pdo = self::$app->pdo();

        $roles = json_decode((string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'roles.custom'")->fetchColumn(), true);
        $roles = is_array($roles) ? $roles : [];
        $originalRoles = $roles;

        $roles['manager'] = ['name' => 'Manager', 'capabilities' => ['user.manage', 'content.create']];
        $roles['super'] = ['name' => 'Super', 'capabilities' => ['settings.manage']];

        $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('roles.custom', ?)
                       ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
            ->execute([json_encode($roles, JSON_UNESCAPED_UNICODE)]);

        $pdo->exec("DELETE FROM users WHERE email IN ('manager@example.com', 'victim@example.com')");
        $insert = $pdo->prepare(
            "INSERT INTO users (username, email, password, role, is_active, email_verified_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, 1, NOW(), NOW(), NOW())"
        );
        $insert->execute(['manager', 'manager@example.com', password_hash('ManagerPass-2026!', PASSWORD_DEFAULT), 'manager']);
        $insert->execute(['victim', 'victim@example.com', password_hash('VictimPass-2026!', PASSWORD_DEFAULT), 'user']);
        $victimId = (int) $pdo->lastInsertId();

        $client = self::$app->client();
        $this->assertTrue($client->loginAs('manager@example.com', 'ManagerPass-2026!'));

        $page = $client->get('/admin/users');
        $this->assertSame(200, $page['status']);

        // Роль с чужим правом создать нельзя — settings.manage отбрасывается.
        $created = $client->request('/admin/users/roles', [
            'csrf' => $client->csrf($page['body']),
            'slug' => 'wider',
            'name' => 'Wider',
            'caps' => ['settings.manage', 'content.create'],
        ], false);
        $this->assertSame(302, $created['status']);

        $saved = json_decode((string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'roles.custom'")->fetchColumn(), true);
        $this->assertNotContains('settings.manage', $saved['wider']['capabilities'] ?? []);
        $this->assertContains('content.create', $saved['wider']['capabilities'] ?? []);

        // Назначить роль с правом выше своего другому пользователю нельзя.
        $assigned = $client->request('/admin/users/' . $victimId, [
            'csrf' => $client->csrf($page['body']),
            'username' => 'victim',
            'email' => 'victim@example.com',
            'role' => 'super',
            'about' => '',
        ], false);
        $this->assertSame(302, $assigned['status']);

        $victimRole = (string) $pdo->query('SELECT role FROM users WHERE id = ' . $victimId)->fetchColumn();
        $this->assertSame('user', $victimRole);

        $pdo->exec("DELETE FROM users WHERE email IN ('manager@example.com', 'victim@example.com')");
        $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('roles.custom', ?)
                       ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
            ->execute([json_encode($originalRoles, JSON_UNESCAPED_UNICODE)]);
    }

    /** Загруженный файл помнит владельца; чужой файл редактор изменить или удалить не может. */
    public function testMediaUploadRecordsOwnerAndProtectsForeignFiles(): void
    {
        $pdo = self::$app->pdo();
        $png = $this->makePng();

        $csrf = $this->client->csrf($this->client->get('/admin/media')['body']);
        $upload = $this->client->postMultipart('/admin/media/upload', ['csrf' => $csrf], [
            'file' => ['name' => 'admin-owner.png', 'content' => $png, 'type' => 'image/png'],
        ]);
        $json = json_decode((string) $upload['body'], true);
        $this->assertIsArray($json, $upload['body']);
        $this->assertSame(1, $json['success'] ?? 0, $upload['body']);
        $adminMediaId = (int) ($json['file']['id'] ?? 0);
        $this->assertGreaterThan(0, $adminMediaId);

        $adminId = (int) $pdo->query("SELECT id FROM users WHERE email = '" . self::$app->email . "'")->fetchColumn();
        $this->assertSame($adminId, (int) $pdo->query('SELECT user_id FROM media WHERE id = ' . $adminMediaId)->fetchColumn());

        $pdo->exec("DELETE FROM users WHERE email = 'editor-media@example.com'");
        $pdo->prepare(
            "INSERT INTO users (username, email, password, role, is_active, email_verified_at, created_at, updated_at)
             VALUES ('editormedia', ?, ?, 'editor', 1, NOW(), NOW(), NOW())"
        )->execute(['editor-media@example.com', password_hash('EditorPass-2026!', PASSWORD_DEFAULT)]);
        $editorId = (int) $pdo->lastInsertId();

        $editor = self::$app->client();
        $this->assertTrue($editor->loginAs('editor-media@example.com', 'EditorPass-2026!'));
        $mediaPage = $editor->get('/admin/media');
        $this->assertSame(200, $mediaPage['status']);
        $editorCsrf = $editor->csrf($mediaPage['body']);

        // Чужой файл: удаление и правка alt отклоняются.
        $editor->request('/admin/media/delete', ['csrf' => $editorCsrf, 'id' => (string) $adminMediaId], false);
        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM media WHERE id = ' . $adminMediaId)->fetchColumn());

        $editor->request('/admin/media/alt', [
            'csrf' => $editorCsrf, 'id' => (string) $adminMediaId, 'alt' => 'Чужой alt',
        ], false);
        $alt = $pdo->query('SELECT alt FROM media WHERE id = ' . $adminMediaId)->fetchColumn();
        $this->assertNotSame('Чужой alt', $alt);

        // Свой файл: владелец записывается и удаление проходит.
        $own = $editor->postMultipart('/admin/media/upload', ['csrf' => $editorCsrf], [
            'file' => ['name' => 'editor-own.png', 'content' => $png, 'type' => 'image/png'],
        ]);
        $ownJson = json_decode((string) $own['body'], true);
        $this->assertIsArray($ownJson, $own['body']);
        $this->assertSame(1, $ownJson['success'] ?? 0, $own['body']);
        $editorMediaId = (int) ($ownJson['file']['id'] ?? 0);
        $this->assertSame($editorId, (int) $pdo->query('SELECT user_id FROM media WHERE id = ' . $editorMediaId)->fetchColumn());

        $editor->request('/admin/media/delete', ['csrf' => $editorCsrf, 'id' => (string) $editorMediaId], false);
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM media WHERE id = ' . $editorMediaId)->fetchColumn());

        $pdo->exec("DELETE FROM users WHERE email = 'editor-media@example.com'");
    }

    /** Смена slug: старый адрес отвечает 301 на новый, а новый контент его не занимает. */
    public function testRenamedPostRedirectsOldSlugPermanently(): void
    {
        $pdo = self::$app->pdo();
        $suffix = bin2hex(random_bytes(3));
        $oldSlug = 'slug-old-' . $suffix;
        $newSlug = 'slug-new-' . $suffix;
        $pdo->exec("DELETE FROM entries WHERE slug IN ('$oldSlug', '$newSlug')");

        $csrf = $this->client->csrf($this->client->get('/admin/entries/create')['body']);
        $created = $this->client->request('/admin/entries', [
            'csrf' => $csrf,
            'title' => 'Старый адрес',
            'slug' => $oldSlug,
            'status' => 'draft',
            'excerpt' => '',
            'content_json' => '{"time":0,"blocks":[{"type":"paragraph","data":{"text":"Текст"}}],"version":"1"}',
        ], false);
        $this->assertSame(302, $created['status']);
        $postId = (int) preg_replace('#^/admin/entries/(\d+)/edit$#', '$1', $created['location']);

        $edit = $this->client->get('/admin/entries/' . $postId . '/edit');
        $this->assertSame(200, $edit['status']);
        $renamed = $this->client->post('/admin/entries/' . $postId, [
            'csrf' => $this->client->csrf($edit['body']),
            'version' => '1',
            'title' => 'Новый адрес',
            'slug' => $newSlug,
            'status' => 'published',
            'excerpt' => '',
            'content_json' => '{"time":0,"blocks":[{"type":"paragraph","data":{"text":"Текст"}}],"version":"1"}',
        ]);
        $this->assertSame(200, $renamed['status']);

        $row = $pdo->query('SELECT slug, version FROM entries WHERE id = ' . $postId)->fetch();
        $this->assertSame($newSlug, $row['slug']);
        $this->assertSame(2, (int) $row['version']);

        $stored = $pdo->query('SELECT entry_id FROM entry_slugs WHERE slug = ' . $pdo->quote($oldSlug))->fetchColumn();
        $this->assertSame($postId, (int) $stored);

        $old = $this->client->request('/' . $oldSlug, null, false);
        $this->assertSame(301, $old['status']);
        $this->assertSame('/' . $newSlug, $old['location']);
        $this->assertSame(200, $this->client->get('/' . $newSlug)['status']);

        // Новый пост не занимает прежний адрес — получает суффикс.
        $create = $this->client->request('/admin/entries', [
            'csrf' => $this->client->csrf($this->client->get('/admin/entries/create')['body']),
            'title' => 'Ещё один пост',
            'slug' => $oldSlug,
            'status' => 'draft',
            'excerpt' => '',
            'content_json' => '{"time":0,"blocks":[{"type":"paragraph","data":{"text":"Текст"}}],"version":"1"}',
        ], false);
        $this->assertSame(302, $create['status']);
        $secondId = (int) preg_replace('#^/admin/entries/(\d+)/edit$#', '$1', $create['location']);
        $secondSlug = (string) $pdo->query('SELECT slug FROM entries WHERE id = ' . $secondId)->fetchColumn();
        $this->assertNotSame($oldSlug, $secondSlug);

        $pdo->exec('DELETE FROM entries WHERE id IN (' . $postId . ', ' . $secondId . ')');
    }

    /** Комментарий к статье уведомляет и соавторов, а не только владельца. */
    public function testCoAuthorReceivesCommentNotification(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("DELETE FROM users WHERE email = 'coauthor-notify@example.com'");
        $pdo->prepare(
            "INSERT INTO users (username, email, password, role, is_active, email_verified_at, created_at, updated_at)
             VALUES ('coauthornotify', ?, ?, 'user', 1, NOW(), NOW(), NOW())"
        )->execute(['coauthor-notify@example.com', password_hash('CoAuthorPass-2026!', PASSWORD_DEFAULT)]);
        $coauthorId = (int) $pdo->lastInsertId();

        $postId = $this->createPost(['title' => 'Пост с соавтором', 'slug' => 'coauthor-notify-' . bin2hex(random_bytes(2))]);
        $pdo->prepare("INSERT INTO entry_authors (entry_id, user_id, role) VALUES (?, ?, 'coauthor')")
            ->execute([$postId, $coauthorId]);
        $pdo->prepare(
            "INSERT INTO comments (entry_id, user_id, author_name, content, status, created_at, updated_at)
             VALUES (?, NULL, 'Гость', 'Комментарий соавтору', 'pending', NOW(), NOW())"
        )->execute([$postId]);
        $commentId = (int) $pdo->lastInsertId();

        $before = (int) $pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = $coauthorId AND type = 'post.comment'")->fetchColumn();

        $csrf = $this->client->csrf($this->client->get('/admin/comments')['body']);
        $this->client->request('/admin/comments/status', [
            'csrf' => $csrf, 'id' => (string) $commentId, 'status' => 'approved',
        ], false);

        $after = (int) $pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = $coauthorId AND type = 'post.comment'")->fetchColumn();
        $this->assertSame($before + 1, $after);

        $pdo->exec("DELETE FROM users WHERE email = 'coauthor-notify@example.com'");
    }

    /** Просмотры записи: счётчик растёт раз в сутки на посетителя, в том числе из кэша. */
    public function testPostViewsCountedOncePerVisitorPerDay(): void
    {
        $pdo = self::$app->pdo();
        $slug = 'views-test-' . bin2hex(random_bytes(3));
        $postId = $this->createPost([
            'title' => 'Пост со счётчиком просмотров',
            'slug' => $slug,
            'published_at' => date('Y-m-d H:i:s', time() - 60),
        ]);

        $this->assertSame(0, (int) $pdo->query('SELECT views FROM entries WHERE id = ' . $postId)->fetchColumn());

        $guest = self::$app->client();
        $page = $guest->get('/' . $slug);
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('Просмотров: 1', $page['body']);

        $this->assertSame(1, (int) $pdo->query('SELECT views FROM entries WHERE id = ' . $postId)->fetchColumn());
        $daily = $pdo->query(
            "SELECT views FROM entry_views_daily WHERE entry_id = $postId AND day = '" . date('Y-m-d') . "'"
        )->fetchColumn();
        $this->assertSame(1, (int) $daily);

        // Тот же посетитель: страница из кэша, просмотр за сутки уже учтён.
        $guest->get('/' . $slug);
        $this->assertSame(1, (int) $pdo->query('SELECT views FROM entries WHERE id = ' . $postId)->fetchColumn());

        // Новый посетитель: страница из кэша, но просмотр засчитывается.
        $other = self::$app->client();
        $otherPage = $other->get('/' . $slug);
        $this->assertSame(200, $otherPage['status']);
        $this->assertSame(2, (int) $pdo->query('SELECT views FROM entries WHERE id = ' . $postId)->fetchColumn());
        $daily = $pdo->query(
            "SELECT views FROM entry_views_daily WHERE entry_id = $postId AND day = '" . date('Y-m-d') . "'"
        )->fetchColumn();
        $this->assertSame(2, (int) $daily);

        $pdo->exec('DELETE FROM entries WHERE id = ' . $postId);
    }

    /** Просмотр под авторизованным пользователем тоже учитывается и виден на дашборде. */
    public function testLoggedInPostViewsAreCountedAndShownOnDashboard(): void
    {
        $pdo = self::$app->pdo();
        $slug = 'views-admin-' . bin2hex(random_bytes(3));
        $postId = $this->createPost([
            'title' => 'Пост для просмотра под админом',
            'slug' => $slug,
            'published_at' => date('Y-m-d H:i:s', time() - 60),
        ]);

        $page = $this->client->get('/' . $slug);
        $this->assertSame(200, $page['status']);
        $this->assertSame(1, (int) $pdo->query('SELECT views FROM entries WHERE id = ' . $postId)->fetchColumn());
        $daily = $pdo->query(
            "SELECT views FROM entry_views_daily WHERE entry_id = $postId AND day = '" . date('Y-m-d') . "'"
        )->fetchColumn();
        $this->assertSame(1, (int) $daily);

        // Повторно за сутки тем же браузером не накручивается.
        $this->client->get('/' . $slug);
        $this->assertSame(1, (int) $pdo->query('SELECT views FROM entries WHERE id = ' . $postId)->fetchColumn());

        $dashboard = $this->client->get('/admin');
        $this->assertSame(200, $dashboard['status']);
        $this->assertStringContainsString('Просмотры', $dashboard['body']);
        $this->assertMatchesRegularExpression(
            '#<div class="dash-stat__value">(\d+)</div>\s*<div class="dash-stat__label">Просмотры</div>#u',
            $dashboard['body']
        );
        preg_match(
            '#<div class="dash-stat__value">(\d+)</div>\s*<div class="dash-stat__label">Просмотры</div>#u',
            $dashboard['body'],
            $m
        );
        $total = (int) $pdo->query('SELECT COALESCE(SUM(views), 0) FROM entries WHERE deleted_at IS NULL')->fetchColumn();
        $this->assertSame($total, (int) ($m[1] ?? -1));

        $pdo->exec('DELETE FROM entries WHERE id = ' . $postId);
    }

    /** Публичная загрузка изображений: автор с правом медиатеки может, гость — нет. */
    public function testPublicMediaUploadEndpoint(): void
    {
        $pdo = self::$app->pdo();
        $png = $this->makePng();
        $csrf = $this->client->csrf($this->client->get('/admin/media')['body']);

        $upload = $this->client->postMultipart('/media/upload', ['csrf' => $csrf], [
            'file' => ['name' => 'public-media.png', 'content' => $png, 'type' => 'image/png'],
        ]);
        $json = json_decode((string) $upload['body'], true);
        $this->assertIsArray($json, $upload['body']);
        $this->assertSame(1, $json['success'] ?? 0, $upload['body']);
        $mediaId = (int) ($json['file']['id'] ?? 0);
        $this->assertGreaterThan(0, $mediaId);

        $adminId = (int) $pdo->query("SELECT id FROM users WHERE email = '" . self::$app->email . "'")->fetchColumn();
        $this->assertSame($adminId, (int) $pdo->query('SELECT user_id FROM media WHERE id = ' . $mediaId)->fetchColumn());

        $guest = self::$app->client();
        $denied = $guest->postMultipart('/media/upload', [], [
            'file' => ['name' => 'guest.png', 'content' => $png, 'type' => 'image/png'],
        ]);
        $deniedJson = json_decode((string) $denied['body'], true);
        $this->assertSame(403, $denied['status']);
        $this->assertIsArray($deniedJson, $denied['body']);
        $this->assertSame(0, $deniedJson['success'] ?? 1);
    }

    /** В очереди вопросов виден текст вопроса и админ-предпросмотр (в т.ч. pending). */
    public function testPendingQuestionBodyVisibleInAdminQueue(): void
    {
        $pdo = self::$app->pdo();
        $slug = 'question-body-' . bin2hex(random_bytes(3));
        $body = 'Подробный текст вопроса, который должен быть виден модератору до одобрения.';
        $postId = $this->createPost([
            'type' => 'question',
            'status' => 'pending',
            'title' => 'Коротко',
            'slug' => $slug,
            'content_json' => json_encode(['time' => 0, 'blocks' => [['type' => 'paragraph', 'data' => ['text' => $body]]]], JSON_UNESCAPED_UNICODE),
            'author_id' => 1,
            'published_at' => null,
        ]);

        $page = $this->client->get('/admin/questions?status=pending');
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString($body, $page['body']);
        $this->assertMatchesRegularExpression('#href="/preview/' . $postId . '/[a-f0-9]+"#', $page['body']);

        preg_match('#href="(/preview/' . $postId . '/[a-f0-9]+)"#', $page['body'], $m);
        $preview = $this->client->get((string) ($m[1] ?? ''));
        $this->assertSame(200, $preview['status']);
        $this->assertStringContainsString($body, $preview['body']);
        $this->assertSame('noindex, nofollow', $preview['headers']['x-robots-tag'] ?? '');
        $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $preview['body']);

        $pdo->exec('DELETE FROM entries WHERE id = ' . $postId);
    }

    /** В очереди вопросов видно имя гостя из метаданных вопроса. */
    public function testGuestQuestionNameShownInAdminQueue(): void
    {
        $pdo = self::$app->pdo();
        $postId = $this->createPost([
            'type' => 'question',
            'status' => 'pending',
            'title' => 'Вопрос гостя',
            'slug' => 'guest-question-' . bin2hex(random_bytes(3)),
            'author_id' => null,
            'published_at' => null,
        ]);
        $pdo->prepare("INSERT INTO entry_meta (entry_id, meta_key, meta_value) VALUES (?, 'question_name', ?)")
            ->execute([$postId, json_encode('Гость Иван', JSON_UNESCAPED_UNICODE)]);

        $page = $this->client->get('/admin/questions?status=pending');
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('Гость Иван', $page['body']);
        $pdo->exec('DELETE FROM entries WHERE id = ' . $postId);
    }

    /** Профиль автора и счётчик не показывают комментарии к черновикам и корзине. */
    public function testAuthorProfileHidesCommentsOnUnpublishedPosts(): void
    {
        $pdo = self::$app->pdo();
        $visibleSlug = 'author-comments-visible-' . bin2hex(random_bytes(3));
        $hiddenSlug = 'author-comments-hidden-' . bin2hex(random_bytes(3));
        $visiblePost = $this->createPost([
            'title' => 'Опубликованная статья',
            'slug' => $visibleSlug,
            'author_id' => 1,
        ]);
        $hiddenPost = $this->createPost([
            'title' => 'Черновик статьи',
            'slug' => $hiddenSlug,
            'author_id' => 1,
            'status' => 'draft',
            'published_at' => null,
        ]);
        $visibleText = 'Видимый комментарий автора ' . bin2hex(random_bytes(2));
        $hiddenText = 'Скрытый комментарий автора ' . bin2hex(random_bytes(2));
        $insert = $pdo->prepare(
            "INSERT INTO comments (entry_id, user_id, author_name, content, status, created_at, updated_at)
             VALUES (?, 1, 'itadmin', ?, 'approved', NOW(), NOW())"
        );
        $insert->execute([$visiblePost, $visibleText]);
        $insert->execute([$hiddenPost, $hiddenText]);

        try {
            $page = $this->client->get('/author/1?tab=comments');
            $this->assertSame(200, $page['status']);
            $this->assertStringContainsString($visibleText, $page['body']);
            $this->assertStringNotContainsString($hiddenText, $page['body']);

            $pdo->exec('UPDATE entries SET deleted_at = NOW() WHERE id = ' . $visiblePost);
            $deleted = $this->client->get('/author/1?tab=comments');
            $this->assertStringNotContainsString($visibleText, $deleted['body']);

            $pdo->exec('UPDATE entries SET deleted_at = NULL WHERE id = ' . $visiblePost);
            $restored = $this->client->get('/author/1?tab=comments');
            $this->assertStringContainsString($visibleText, $restored['body']);
        } finally {
            $pdo->exec('DELETE FROM entries WHERE id IN (' . $visiblePost . ', ' . $hiddenPost . ')');
        }
    }

    /** Комментарии и реакции работают для unlisted и members, но не для закрытых записей. */
    public function testNonPublicPostActionsFollowViewAccess(): void
    {
        $pdo = self::$app->pdo();
        $originalReactions = (string) $pdo->query(
            "SELECT setting_value FROM settings WHERE setting_key = 'reactions.posts_mode'"
        )->fetchColumn();
        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('reactions.posts_mode','likes')
            ON DUPLICATE KEY UPDATE setting_value = 'likes'");

        $unlistedSlug = 'unlisted-actions-' . bin2hex(random_bytes(3));
        $membersSlug = 'members-actions-' . bin2hex(random_bytes(3));
        $unlisted = $this->createPost([
            'title' => 'По ссылке',
            'slug' => $unlistedSlug,
            'visibility' => 'unlisted',
        ]);
        $members = $this->createPost([
            'title' => 'Только участникам',
            'slug' => $membersSlug,
            'visibility' => 'members',
        ]);

        try {
            $guest = new TestClient(self::$app);
            $page = $guest->get('/' . $unlistedSlug);
            $this->assertSame(200, $page['status']);
            $this->assertStringContainsString('action="/comment"', $page['body']);
            $this->assertStringContainsString('data-reaction-type="post"', $page['body']);

            $guest->request('/comment', [
                'slug' => $unlistedSlug,
                'content' => 'Комментарий к записи по ссылке',
                'author_name' => 'Гость',
                'author_email' => 'guest@example.com',
                'comment_started' => (string) (time() - 30),
                'website' => '',
                'csrf' => $guest->csrfCookie(),
            ], false);
            $this->assertSame(1, (int) $pdo->query(
                "SELECT COUNT(*) FROM comments WHERE entry_id = " . $unlisted . " AND content = 'Комментарий к записи по ссылке'"
            )->fetchColumn());

            $reaction = $guest->request('/reactions/toggle', [
                'type' => 'post', 'target_id' => (string) $unlisted, 'kind' => 'like',
                'csrf' => $guest->csrfCookie(),
            ], false);
            $this->assertSame(200, $reaction['status'], $reaction['body']);
            $decoded = json_decode($reaction['body'], true);
            $this->assertTrue((bool) ($decoded['ok'] ?? false));

            // Гость не видит members-запись и не может оставить действие напрямую.
            $this->assertSame(404, $guest->get('/' . $membersSlug)['status']);
            $denied = $guest->request('/comment', [
                'slug' => $membersSlug,
                'content' => 'Обход доступа',
                'author_name' => 'Гость',
                'author_email' => 'guest@example.com',
                'comment_started' => (string) (time() - 30),
                'website' => '',
                'csrf' => $guest->csrfCookie(),
            ], false);
            $this->assertSame(404, $denied['status']);
            $deniedReaction = $guest->request('/reactions/toggle', [
                'type' => 'post', 'target_id' => (string) $members, 'kind' => 'like',
                'csrf' => $guest->csrfCookie(),
            ], false);
            $this->assertSame(404, $deniedReaction['status']);

            // Вошедший участник видит members-запись, форму и может поставить реакцию.
            $membersPage = $this->client->get('/' . $membersSlug);
            $this->assertSame(200, $membersPage['status']);
            $this->assertStringContainsString('action="/comment"', $membersPage['body']);
            $membersReaction = $this->client->request('/reactions/toggle', [
                'type' => 'post', 'target_id' => (string) $members, 'kind' => 'like',
                'csrf' => $this->client->csrfCookie(),
            ], false);
            $this->assertSame(200, $membersReaction['status'], $membersReaction['body']);
            $decoded = json_decode($membersReaction['body'], true);
            $this->assertTrue((bool) ($decoded['ok'] ?? false));
        } finally {
            if ($originalReactions === '') {
                $pdo->exec("DELETE FROM settings WHERE setting_key = 'reactions.posts_mode'");
            } else {
                $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'reactions.posts_mode'")
                    ->execute([$originalReactions]);
            }
            $pdo->exec('DELETE FROM entries WHERE id IN (' . $unlisted . ', ' . $members . ')');
        }
    }

    /** Ответ не дублируется автору-родителю, а явная подписка сильнее общего уведомления. */
    public function testCommentReplyNotificationPriority(): void
    {
        $pdo = self::$app->pdo();
        $post1 = $this->createPost(['title' => 'Пост для ответов 1', 'slug' => 'reply-priority-1-' . bin2hex(random_bytes(3))]);
        $post2 = $this->createPost(['title' => 'Пост для ответов 2', 'slug' => 'reply-priority-2-' . bin2hex(random_bytes(3))]);
        $pdo->prepare(
            "INSERT INTO users (username, email, password, role, is_active, email_verified_at, created_at, updated_at)
             VALUES ('replyuser', 'reply-user@example.com', ?, 'user', 1, NOW(), NOW(), NOW())"
        )->execute([password_hash('ReplyPass-2026!', PASSWORD_DEFAULT)]);
        $userId = (int) $pdo->lastInsertId();

        try {
            // 1. Автор статьи — автор родительского комментария: одно личное уведомление.
            $pdo->prepare(
                "INSERT INTO comments (entry_id, user_id, author_name, content, status, created_at, updated_at)
                 VALUES (?, 1, 'itadmin', 'Корневой комментарий автора', 'approved', NOW(), NOW())"
            )->execute([$post1]);
            $root1 = (int) $pdo->lastInsertId();
            $pdo->prepare(
                "INSERT INTO comments (entry_id, parent_id, user_id, author_name, content, status, created_at, updated_at)
                 VALUES (?, ?, ?, 'replyuser', 'Ответ на комментарий автора', 'pending', NOW(), NOW())"
            )->execute([$post1, $root1, $userId]);
            $reply1 = (int) $pdo->lastInsertId();
            $beforeId = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM notifications WHERE user_id = 1")->fetchColumn();

            $csrf = $this->client->csrf($this->client->get('/admin/comments')['body']);
            $this->client->request('/admin/comments/status', [
                'csrf' => $csrf, 'id' => (string) $reply1, 'status' => 'approved',
            ], false);

            $new = $pdo->query(
                "SELECT type FROM notifications WHERE user_id = 1 AND id > " . $beforeId . " ORDER BY id ASC"
            )->fetchAll(PDO::FETCH_COLUMN);
            $this->assertSame(['comment.reply'], $new);

            // 2. Автор отключил общие уведомления и подписался на чужую ветку.
            $pdo->exec('UPDATE users SET notify_activity = 0 WHERE id = 1');
            $pdo->prepare(
                "INSERT INTO comments (entry_id, user_id, author_name, content, status, created_at, updated_at)
                 VALUES (?, ?, 'replyuser', 'Корневой комментарий участника', 'approved', NOW(), NOW())"
            )->execute([$post2, $userId]);
            $root2 = (int) $pdo->lastInsertId();
            $pdo->prepare(
                "INSERT IGNORE INTO subscriptions (user_id, target_type, target_id, created_at)
                 VALUES (1, 'comment_thread', ?, NOW())"
            )->execute([$root2]);
            $pdo->prepare(
                "INSERT INTO comments (entry_id, parent_id, user_id, author_name, content, status, created_at, updated_at)
                 VALUES (?, ?, NULL, 'Гость', 'Ответ гостя в ветке', 'pending', NOW(), NOW())"
            )->execute([$post2, $root2]);
            $reply2 = (int) $pdo->lastInsertId();
            $beforeId = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM notifications WHERE user_id = 1")->fetchColumn();
            $csrf = $this->client->csrf($this->client->get('/admin/comments')['body']);
            $this->client->request('/admin/comments/status', [
                'csrf' => $csrf, 'id' => (string) $reply2, 'status' => 'approved',
            ], false);

            $new2 = $pdo->query(
                "SELECT type FROM notifications WHERE user_id = 1 AND id > " . $beforeId . " ORDER BY id ASC"
            )->fetchAll(PDO::FETCH_COLUMN);
            $this->assertSame(['comment.thread_reply'], $new2);
        } finally {
            $pdo->exec('UPDATE users SET notify_activity = 1 WHERE id = 1');
            $pdo->exec('DELETE FROM subscriptions WHERE user_id = 1 AND target_type = \'comment_thread\' AND target_id IN (SELECT id FROM comments WHERE entry_id IN (' . $post1 . ', ' . $post2 . '))');
            $pdo->exec('DELETE FROM entries WHERE id IN (' . $post1 . ', ' . $post2 . ')');
            $pdo->exec('DELETE FROM users WHERE id = ' . $userId);
        }
    }

    /** Уведомление webmention ведёт на блок упоминаний, а для удалённой статьи — в список. */
    public function testWebmentionNotificationLinksToPostAndHandlesMissingPost(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES
            ('webmention.enabled','1'),('webmention.moderation','0'),('webmention.verify_source','0')
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $slug = 'webmention-link-' . bin2hex(random_bytes(3));
        $postId = $this->createPost(['title' => 'Пост про ссылку', 'slug' => $slug]);
        $source = 'https://external.example/mention-' . bin2hex(random_bytes(2));
        $result = $this->client->request(self::$app->url('/webmention'), [
            'source' => $source,
            'target' => self::$app->url('/' . $slug),
        ], false);
        $this->assertSame(202, $result['status'], $result['body']);

        $row = $pdo->query(
            "SELECT id, url, data_json FROM notifications WHERE user_id = 1 AND type = 'webmention.received' ORDER BY id DESC LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('/' . $slug . '#mentions', $row['url']);
        $data = json_decode((string) $row['data_json'], true);
        $this->assertSame($source, $data['source'] ?? null);

        $public = $this->client->get('/' . $slug)['body'];
        $this->assertStringContainsString('id="mentions"', $public);

        $opened = $this->client->request('/notifications/open/' . $row['id'], null, false);
        $this->assertSame(302, $opened['status']);
        $this->assertStringContainsString('/' . $slug . '#mentions', $opened['location']);

        // После удаления статьи уведомление возвращает в список с сообщением.
        $pdo->exec('DELETE FROM entries WHERE id = ' . $postId);
        $pdo->prepare("INSERT INTO notifications (user_id, type, url, target_type, target_id, data_json, created_at)
            VALUES (1, 'webmention.received', ?, 'post', ?, '{}', NOW())")
            ->execute(['/' . $slug . '#mentions', $postId]);
        $missingId = (int) $pdo->lastInsertId();
        $missing = $this->client->request('/notifications/open/' . $missingId, null, false);
        $this->assertSame(302, $missing['status']);
        $this->assertStringContainsString('/notifications', $missing['location']);
        $flash = $this->client->get('/notifications')['body'];
        $this->assertStringContainsString('уже недоступна', $flash);
    }

    /** Автосохранение черновика не сбрасывает кэш публичных страниц. */
    public function testAutosaveKeepsPageCache(): void
    {
        $pdo = self::$app->pdo();
        $postId = $this->createPost([
            'title' => 'Пост для автосохранения',
            'slug' => 'autosave-cache-' . bin2hex(random_bytes(3)),
        ]);
        $cacheDir = self::$app->dir . '/storage/cache';
        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0775, true);
        }
        $control = $cacheDir . '/control.html';
        file_put_contents($control, '<html>cache control</html>');
        $controlMeta = $cacheDir . '/control.meta';
        file_put_contents($controlMeta, '{}');

        try {
            $edit = $this->client->get('/admin/entries/' . $postId . '/edit');
            $csrf = $this->client->csrf($edit['body']);
            $saved = $this->client->post('/admin/entries/' . $postId . '/autosave', [
                'csrf' => $csrf,
                'title' => 'Черновик',
                'excerpt' => '',
                'content_json' => '{"time":1,"blocks":[{"type":"paragraph","data":{"text":"Автосохранение"}}]}',
            ]);
            $this->assertSame(200, $saved['status']);
            $data = json_decode($saved['body'], true);
            $this->assertSame(1, (int) ($data['ok'] ?? 0));
            $this->assertFileExists($control, 'кэш публичных страниц должен сохраниться');
            $this->assertFileExists($controlMeta);
        } finally {
            @unlink($control);
            @unlink($controlMeta);
            $pdo->exec('DELETE FROM entries WHERE id = ' . $postId);
        }
    }

    /** Ссылка из оплаченного заказа ведёт на версию записи того же языка. */
    public function testPaidOrderLinksToPostLanguageVersion(): void
    {
        $pdo = self::$app->pdo();
        $slug = 'order-locale-' . bin2hex(random_bytes(3));
        $group = 'order-group-' . bin2hex(random_bytes(4));
        $ruId = $this->createPost([
            'title' => 'Русская версия заказа',
            'slug' => $slug,
            'locale' => 'ru',
            'translation_group' => $group,
            'price' => 29900,
            'currency' => 'RUB',
        ]);
        $enId = $this->createPost([
            'title' => 'English order version',
            'slug' => $slug,
            'locale' => 'en',
            'translation_group' => $group,
            'price' => 29900,
            'currency' => 'RUB',
        ]);

        $pdo->exec(
            "INSERT INTO settings (setting_key, setting_value) VALUES
                ('content_i18n.enabled','1'),
                ('content_i18n.url_strategy','prefix'),
                ('content_i18n.locales','[\"ru\",\"en\"]')
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );
        @touch(self::$app->dir . '/routes/map.php');
        $this->clearCache();

        $adminId = (int) $pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        $stmt = $pdo->prepare(
            "INSERT INTO payment_orders
                (user_id, kind, resource_type, resource_id, title, amount, currency, status, provider, paid_at, created_at, updated_at)
             VALUES (?, 'post', 'post', ?, 'English order version', 29900, 'RUB', 'paid', 'robokassa', NOW(), NOW(), NOW())"
        );
        $stmt->execute([$adminId, $enId]);
        $orderId = (int) $pdo->lastInsertId();

        try {
            $page = $this->client->get('/pay/order/' . $orderId);
            $this->assertSame(200, $page['status']);
            $this->assertStringContainsString('href="/en/' . $slug . '"', $page['body']);
            $this->assertStringNotContainsString('href="/' . $slug . '"', $page['body']);
            $this->assertStringContainsString('class="content-shell stats-page"', $page['body']);
            $this->assertStringContainsString('class="pay-panel"', $page['body']);
            $this->assertStringContainsString('pay-panel__status--paid', $page['body']);

            $english = $this->client->get('/en/' . $slug);
            $this->assertSame(200, $english['status']);
            $this->assertStringContainsString('English order version', $english['body']);
            $russian = $this->client->get('/' . $slug);
            $this->assertSame(200, $russian['status']);
            $this->assertStringContainsString('Русская версия заказа', $russian['body']);
        } finally {
            $pdo->exec('DELETE FROM payment_orders WHERE id = ' . $orderId);
            $pdo->exec('DELETE FROM entries WHERE id IN (' . $ruId . ', ' . $enId . ')');
            $pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'content_i18n.%'");
            @touch(self::$app->dir . '/routes/map.php');
            $this->clearCache();
        }
    }

    /** Страница платного материала без доступа оформлена общими компонентами. */
    public function testPaidPostPaywallUsesSharedDesign(): void
    {
        $pdo = self::$app->pdo();
        $slug = 'paid-design-' . bin2hex(random_bytes(3));
        $postId = $this->createPost([
            'title' => 'Платный материал для проверки дизайна',
            'slug' => $slug,
            'price' => 100,
            'currency' => 'RUB',
        ]);

        try {
            $guest = new TestClient(self::$app);
            $page = $guest->get('/' . $slug);
            $this->assertSame(200, $page['status']);
            $this->assertStringContainsString('class="content-shell stats-page"', $page['body']);
            $this->assertStringContainsString('class="pay-panel"', $page['body']);
            $this->assertStringNotContainsString('class="card border-0', $page['body']);
        } finally {
            $pdo->exec('DELETE FROM entries WHERE id = ' . $postId);
        }
    }

    /** После отключения второго языка его материалы пропадают из ленты. */
    public function testDisabledLanguagePostsAreHiddenFromFeed(): void
    {
        $pdo = self::$app->pdo();
        $ruSlug = 'feed-locale-ru-' . bin2hex(random_bytes(3));
        $enSlug = 'feed-locale-en-' . bin2hex(random_bytes(3));
        $ruTitle = 'Лента только русская ' . bin2hex(random_bytes(2));
        $enTitle = 'Hidden English feed post ' . bin2hex(random_bytes(2));
        $ruId = $this->createPost([
            'title' => $ruTitle,
            'slug' => $ruSlug,
            'locale' => 'ru',
            'translation_group' => 'feed-group-' . bin2hex(random_bytes(4)),
        ]);
        $enId = $this->createPost([
            'title' => $enTitle,
            'slug' => $enSlug,
            'locale' => 'en',
            'translation_group' => 'feed-group-' . bin2hex(random_bytes(4)),
        ]);
        $pdo->exec(
            "INSERT INTO settings (setting_key, setting_value) VALUES
                ('content_i18n.enabled','1'),
                ('content_i18n.url_strategy','none'),
                ('content_i18n.locales','[\"ru\"]')
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );
        $this->clearCache();

        try {
            $home = $this->client->get('/?sort=latest');
            $this->assertSame(200, $home['status']);
            $this->assertStringContainsString($ruTitle, $home['body']);
            $this->assertStringNotContainsString($enTitle, $home['body']);
            $this->assertSame(404, $this->client->get('/' . $enSlug)['status']);
        } finally {
            $pdo->exec('DELETE FROM entries WHERE id IN (' . $ruId . ', ' . $enId . ')');
            $pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'content_i18n.%'");
            $this->clearCache();
        }
    }

    /** Отложенный перевод не скрывает опубликованный оригинал до своей даты. */
    public function testScheduledTranslationKeepsOriginalUntilPublished(): void
    {
        $pdo = self::$app->pdo();
        $group = 'scheduled-group-' . bin2hex(random_bytes(4));
        $ruTitle = 'Оригинал до перевода ' . bin2hex(random_bytes(2));
        $enTitle = 'Scheduled English translation ' . bin2hex(random_bytes(2));
        $ruId = $this->createPost([
            'title' => $ruTitle,
            'slug' => 'sched-orig-' . bin2hex(random_bytes(3)),
            'locale' => 'ru',
            'translation_group' => $group,
        ]);
        $enId = $this->createPost([
            'title' => $enTitle,
            'slug' => 'sched-en-' . bin2hex(random_bytes(3)),
            'locale' => 'en',
            'translation_group' => $group,
            'published_at' => '2099-01-01 00:00:00',
        ]);
        $pdo->exec(
            "INSERT INTO settings (setting_key, setting_value) VALUES
                ('content_i18n.enabled','1'),
                ('content_i18n.url_strategy','prefix'),
                ('content_i18n.locales','[\"ru\",\"en\"]')
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );
        @touch(self::$app->dir . '/routes/map.php');
        $this->clearCache();

        try {
            $before = $this->client->get('/en?sort=latest');
            $this->assertSame(200, $before['status']);
            $this->assertStringContainsString($ruTitle, $before['body']);
            $this->assertStringNotContainsString($enTitle, $before['body']);

            $pdo->exec("UPDATE entries SET published_at = NOW() - INTERVAL 1 MINUTE WHERE id = " . $enId);
            $this->clearCache();
            $after = $this->client->get('/en?sort=latest');
            $this->assertSame(200, $after['status']);
            $this->assertStringContainsString($enTitle, $after['body']);
            $this->assertStringNotContainsString($ruTitle, $after['body']);
        } finally {
            $pdo->exec('DELETE FROM entries WHERE id IN (' . $ruId . ', ' . $enId . ')');
            $pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'content_i18n.%'");
            @touch(self::$app->dir . '/routes/map.php');
            $this->clearCache();
        }
    }

    /** Сообщение о сохранении настроек плагина подставляет переведённое имя. */
    public function testPluginSettingsMessageUsesTranslatedName(): void
    {
        $page = $this->client->get('/admin/plugins/yookassa');
        $this->assertSame(200, $page['status']);

        $saved = $this->client->post('/admin/plugins/yookassa', [
            'csrf' => $this->client->csrf($page['body']),
            'enabled' => '1',
            'shop_id' => '',
            'secret_key' => '',
        ]);

        $this->assertSame(200, $saved['status']);
        $this->assertStringContainsString('Настройки плагина «ЮKassa» сохранены', $saved['body']);
        $this->assertStringNotContainsString('plugin.yookassa.name', $saved['body']);
    }

    private function makePng(): string
    {
        $image = imagecreatetruecolor(40, 40);
        $this->assertNotFalse($image);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        return $png;
    }

    private function clearCache(): void
    {
        $dir = self::$app->dir . '/storage/cache';
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
    }

}
