<?php

declare(strict_types=1);

use App\Services\Export\ContentImport;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/TestApp.php';
require_once __DIR__ . '/../Support/TestClient.php';

/**
 * Быстрый HTTP-smoke админки на изолированном стенде: без браузера и JS.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
#[\PHPUnit\Framework\Attributes\Group('smoke')]
final class AdminSmokeTest extends TestCase
{
    private static ?TestApp $app = null;
    private static string $skip = '';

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
            if (!str_starts_with($reason, 'Не удалось подготовить тестовый стенд')) {
                $this->markTestSkipped($reason);
            }
            $this->fail($reason);
        }

        // В smoke-контуре не проверяем 2FA, но оставляем политику пустой.
        self::$app->pdo()->exec(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('auth.totp_required_roles','')
             ON DUPLICATE KEY UPDATE setting_value = ''"
        );
    }

    public function testAdminAuthSmoke(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("DELETE FROM rate_limits WHERE endpoint_action IN ('login','2fa')");

        $client = self::$app->client();

        $guest = $client->request('/admin/entries', null, false);
        $this->assertSame(302, $guest['status']);
        $this->assertStringContainsString('/login', $guest['location']);

        $loginPage = $client->get('/login');
        $this->assertSame(200, $loginPage['status']);
        $wrong = $client->request('/login', [
            'csrf' => $client->csrf($loginPage['body']),
            'email' => self::$app->email,
            'password' => 'Wrong-Pass-2026!',
        ], false);
        $this->assertSame(302, $wrong['status']);
        $this->assertStringContainsString('/login', $wrong['location']);

        $stillGuest = $client->request('/admin/entries', null, false);
        $this->assertSame(302, $stillGuest['status']);
        $this->assertStringContainsString('/login', $stillGuest['location']);

        $this->assertTrue($client->loginAs(self::$app->email, self::$app->password));
        $this->assertSame(200, $client->get('/admin')['status']);
        $this->assertSame(200, $client->get('/admin/entries')['status']);

        $account = $client->get('/account');
        $this->assertSame(200, $account['status']);
        $logout = $client->request('/logout', ['csrf' => $client->csrf($account['body'])], false);
        $this->assertSame(302, $logout['status']);

        $afterLogout = $client->request('/admin/entries', null, false);
        $this->assertSame(302, $afterLogout['status']);
        $this->assertStringContainsString('/login', $afterLogout['location']);
    }

    public function testAdminPostCreateSmoke(): void
    {
        $pdo = self::$app->pdo();
        $adminId = (int) $pdo->query("SELECT id FROM users WHERE email = " . $pdo->quote(self::$app->email))->fetchColumn();
        $this->assertGreaterThan(0, $adminId);

        $suffix = bin2hex(random_bytes(4));
        $categorySlug = 'smoke-cat-' . $suffix;
        $pdo->prepare(
            'INSERT INTO `taxonomies` (`taxonomy`, `locale`, `name`, `slug`, `created_at`)
             VALUES (?, ?, ?, ?, NOW())'
        )->execute(['category', 'ru', 'Smoke category ' . $suffix, $categorySlug]);
        $categoryId = (int) $pdo->lastInsertId();

        $title = 'Smoke post ' . $suffix;
        $slug = 'smoke-post-' . $suffix;
        $bodyText = 'Smoke paragraph body ' . $suffix;
        $content = json_encode([
            'time' => 0,
            'blocks' => [['type' => 'paragraph', 'data' => ['text' => $bodyText]]],
        ], JSON_UNESCAPED_UNICODE);

        $client = self::$app->client();
        $client->login();

        $createPage = $client->get('/admin/entries/create');
        $this->assertSame(200, $createPage['status']);
        $csrf = $client->csrf($createPage['body']);
        $this->assertNotSame('', $csrf);

        $created = $client->request('/admin/entries', [
            'csrf' => $csrf,
            'title' => $title,
            'slug' => $slug,
            'status' => 'published',
            'excerpt' => '',
            'content_json' => $content,
            'tags' => 'smoke, e2e',
            'category_id' => (string) $categoryId,
            'cover_id' => '',
        ], false);

        $this->assertSame(302, $created['status']);
        $this->assertMatchesRegularExpression('#/admin/entries/\d+/edit$#', $created['location']);
        $postId = (int) preg_replace('#^/admin/entries/(\d+)/edit$#', '$1', $created['location']);

        $row = $pdo->query('SELECT title, status, slug, content_json FROM entries WHERE id = ' . $postId)->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame($title, $row['title']);
        $this->assertSame('published', $row['status']);
        $this->assertSame($slug, $row['slug']);
        $this->assertStringContainsString($bodyText, (string) $row['content_json']);

        $categoryLinks = (int) $pdo->query(
            'SELECT COUNT(*) FROM term_relationships tr
             JOIN taxonomies t ON t.id = tr.taxonomy_id
             WHERE tr.entry_id = ' . $postId . ' AND t.taxonomy = \'category\' AND t.id = ' . $categoryId
        )->fetchColumn();
        $this->assertSame(1, $categoryLinks);

        $tagLinks = (int) $pdo->query(
            'SELECT COUNT(*) FROM term_relationships tr
             JOIN taxonomies t ON t.id = tr.taxonomy_id
             WHERE tr.entry_id = ' . $postId . ' AND t.taxonomy = \'tag\' AND t.slug IN (\'smoke\', \'e2e\')'
        )->fetchColumn();
        $this->assertSame(2, $tagLinks);

        $public = self::$app->client()->get('/' . $slug);
        $this->assertSame(200, $public['status']);
        $this->assertStringContainsString($title, $public['body']);
        $this->assertStringContainsString($bodyText, $public['body']);

        $editPage = $client->get('/admin/entries/' . $postId . '/edit');
        $this->assertSame(200, $editPage['status']);
        $this->assertStringContainsString($title, $editPage['body']);
        $this->assertStringContainsString($bodyText, $editPage['body']);
    }

    public function testAdminPostEditConflictSmoke(): void
    {
        $pdo = self::$app->pdo();
        $adminId = (int) $pdo->query("SELECT id FROM users WHERE email = " . $pdo->quote(self::$app->email))->fetchColumn();
        $this->assertGreaterThan(0, $adminId);

        $suffix = bin2hex(random_bytes(4));
        $slug = 'smoke-edit-' . $suffix;
        $oldBody = 'Old smoke body ' . $suffix;
        $newBody = 'New smoke body ' . $suffix;
        $insert = $pdo->prepare(
            "INSERT INTO entries (type, status, title, slug, content_json, author_id, published_at, created_at, updated_at, version)
             VALUES ('post', 'published', ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 1 MINUTE), NOW(), NOW(), 1)"
        );
        $insert->execute([
            'Old smoke title ' . $suffix,
            $slug,
            json_encode(['time' => 0, 'blocks' => [['type' => 'paragraph', 'data' => ['text' => $oldBody]]]], JSON_UNESCAPED_UNICODE),
            $adminId,
        ]);
        $postId = (int) $pdo->lastInsertId();

        $client = self::$app->client();
        $client->login();
        $editPage = $client->get('/admin/entries/' . $postId . '/edit');
        $this->assertSame(200, $editPage['status']);
        $csrf = $client->csrf($editPage['body']);
        $this->assertNotSame('', $csrf);

        $newTitle = 'New smoke title ' . $suffix;
        $newContent = json_encode([
            'time' => 0,
            'blocks' => [['type' => 'paragraph', 'data' => ['text' => $newBody]]],
        ], JSON_UNESCAPED_UNICODE);
        $saved = $client->request('/admin/entries/' . $postId, [
            'csrf' => $csrf,
            'version' => '1',
            'title' => $newTitle,
            'slug' => $slug,
            'status' => 'published',
            'excerpt' => '',
            'content_json' => $newContent,
            'tags' => '',
            'category_id' => '',
            'cover_id' => '',
        ], false);
        $this->assertSame(302, $saved['status']);

        $row = $pdo->query('SELECT title, content_json, version FROM entries WHERE id = ' . $postId)->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame($newTitle, $row['title']);
        $this->assertSame(2, (int) $row['version']);
        $this->assertStringContainsString($newBody, (string) $row['content_json']);

        $public = self::$app->client()->get('/' . $slug);
        $this->assertSame(200, $public['status']);
        $this->assertStringContainsString($newTitle, $public['body']);
        $this->assertStringContainsString($newBody, $public['body']);

        $staleTitle = 'Stale smoke title ' . $suffix;
        $staleContent = json_encode([
            'time' => 0,
            'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Stale smoke body']]],
        ], JSON_UNESCAPED_UNICODE);
        $stale = $client->request('/admin/entries/' . $postId, [
            'csrf' => $csrf,
            'version' => '1',
            'title' => $staleTitle,
            'slug' => $slug,
            'status' => 'published',
            'excerpt' => '',
            'content_json' => $staleContent,
            'tags' => '',
            'category_id' => '',
            'cover_id' => '',
        ], false);
        $this->assertSame(302, $stale['status']);

        $after = $pdo->query('SELECT title, content_json, version FROM entries WHERE id = ' . $postId)->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($after);
        $this->assertSame($newTitle, $after['title']);
        $this->assertSame(2, (int) $after['version']);
        $this->assertStringContainsString($newBody, (string) $after['content_json']);

        $autosave = $pdo->query(
            'SELECT title FROM entry_autosaves WHERE entry_id = ' . $postId . ' AND user_id = ' . $adminId . ' LIMIT 1'
        )->fetchColumn();
        $this->assertSame($staleTitle, $autosave);
    }

    public function testAdminMediaCoverSmoke(): void
    {
        $pdo = self::$app->pdo();
        $adminId = (int) $pdo->query("SELECT id FROM users WHERE email = " . $pdo->quote(self::$app->email))->fetchColumn();
        $this->assertGreaterThan(0, $adminId);

        $client = self::$app->client();
        $client->login();

        $picker = $client->get('/admin/media/picker?tab=all');
        $this->assertSame(200, $picker['status']);
        $pickerJson = json_decode((string) $picker['body'], true);
        $this->assertIsArray($pickerJson, $picker['body']);
        $csrf = (string) ($pickerJson['csrf'] ?? '');
        $this->assertNotSame('', $csrf);

        $suffix = bin2hex(random_bytes(4));
        $upload = $client->postMultipart('/admin/media/upload', ['csrf' => $csrf], [
            'file' => [
                'name' => 'smoke-cover-' . $suffix . '.png',
                'content' => $this->makePng(),
                'type' => 'image/png',
            ],
        ]);
        $this->assertSame(200, $upload['status'], $upload['body']);
        $uploadJson = json_decode((string) $upload['body'], true);
        $this->assertIsArray($uploadJson, $upload['body']);
        $this->assertSame(1, $uploadJson['success'] ?? 0, $upload['body']);
        $mediaId = (int) ($uploadJson['file']['id'] ?? 0);
        $this->assertGreaterThan(0, $mediaId);

        $media = $pdo->query('SELECT path, user_id FROM media WHERE id = ' . $mediaId)->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($media);
        $this->assertSame($adminId, (int) $media['user_id']);
        $path = ltrim((string) $media['path'], '/');
        $this->assertNotSame('', $path);
        $this->assertFileExists(self::$app->dir . '/public/' . $path);

        $slug = 'smoke-cover-post-' . $suffix;
        $title = 'Smoke cover post ' . $suffix;
        $content = json_encode([
            'time' => 0,
            'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Smoke cover body']]],
        ], JSON_UNESCAPED_UNICODE);
        $createPage = $client->get('/admin/entries/create');
        $this->assertSame(200, $createPage['status']);
        $created = $client->request('/admin/entries', [
            'csrf' => $client->csrf($createPage['body']),
            'title' => $title,
            'slug' => $slug,
            'status' => 'published',
            'excerpt' => '',
            'content_json' => $content,
            'tags' => '',
            'category_id' => '',
            'cover_id' => (string) $mediaId,
        ], false);
        $this->assertSame(302, $created['status']);
        $postId = (int) preg_replace('#^/admin/entries/(\d+)/edit$#', '$1', $created['location']);
        $this->assertGreaterThan(0, $postId);
        $this->assertSame(
            $mediaId,
            (int) $pdo->query('SELECT cover_id FROM entries WHERE id = ' . $postId)->fetchColumn()
        );

        $editPage = $client->get('/admin/entries/' . $postId . '/edit');
        $this->assertSame(200, $editPage['status']);
        $this->assertStringContainsString('name="cover_id"', $editPage['body']);
        $this->assertStringContainsString('cover-preview', $editPage['body']);

        $public = self::$app->client()->get('/' . $slug);
        $this->assertSame(200, $public['status']);
        $this->assertStringContainsString('class="m-cover"', $public['body']);
    }

    public function testAdminSettingsSmoke(): void
    {
        $pdo = self::$app->pdo();
        $original = $pdo->query(
            "SELECT setting_key, setting_value FROM settings
             WHERE setting_key IN ('site.name', 'site.theme')"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        $originalName = (string) ($original['site.name'] ?? 'Smoke blog');
        $originalTheme = (string) ($original['site.theme'] ?? 'default');

        $client = self::$app->client();
        $client->login();

        try {
            $suffix = bin2hex(random_bytes(4));
            $newName = 'Smoke site ' . $suffix;
            $page = $client->get('/admin/settings?tab=site');
            $this->assertSame(200, $page['status']);
            $csrf = $client->csrf($page['body']);
            $this->assertNotSame('', $csrf);

            $saved = $client->request('/admin/settings', [
                'csrf' => $csrf,
                'section' => 'site',
                'site_name' => $newName,
                'site_description' => '',
                'posts_per_page' => '10',
                'default_lang' => 'ru',
                'registration_enabled' => '1',
                'site_blog_mode' => 'personal',
                'site_donate_mode' => 'author',
            ], false);
            $this->assertSame(302, $saved['status']);
            $this->assertSame($newName, (string) $pdo->query(
                "SELECT setting_value FROM settings WHERE setting_key = 'site.name'"
            )->fetchColumn());

            $home = self::$app->client()->get('/');
            $this->assertSame(200, $home['status']);
            $this->assertStringContainsString($newName, $home['body']);

            $invalid = $client->request('/admin/settings', [
                'csrf' => $csrf,
                'section' => 'site',
                'site_name' => '',
                'site_description' => '',
                'posts_per_page' => '10',
                'default_lang' => 'ru',
                'site_blog_mode' => 'personal',
                'site_donate_mode' => 'author',
            ], false);
            $this->assertSame(302, $invalid['status']);
            $this->assertSame($newName, (string) $pdo->query(
                "SELECT setting_value FROM settings WHERE setting_key = 'site.name'"
            )->fetchColumn());

            $themesPage = $client->get('/admin/themes');
            $this->assertSame(200, $themesPage['status']);
            $themesCsrf = $client->csrf($themesPage['body']);
            $targetTheme = $originalTheme === 'habra' ? 'default' : 'habra';
            $activated = $client->request('/admin/themes/activate', [
                'csrf' => $themesCsrf,
                'slug' => $targetTheme,
            ], false);
            $this->assertSame(302, $activated['status']);
            $this->assertSame($targetTheme, (string) $pdo->query(
                "SELECT setting_value FROM settings WHERE setting_key = 'site.theme'"
            )->fetchColumn());
            $themedHome = self::$app->client()->get('/');
            $this->assertSame(200, $themedHome['status']);
        } finally {
            $restore = $pdo->prepare(
                "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
            );
            $restore->execute(['site.name', $originalName]);
            $restore->execute(['site.theme', $originalTheme]);
        }
    }

    public function testAdminImportSmoke(): void
    {
        $pdo = self::$app->pdo();
        $suffix = bin2hex(random_bytes(4));
        $slug = 'smoke-import-' . $suffix;
        $title = 'Smoke import post ' . $suffix;
        $bodyText = 'Smoke import body ' . $suffix;
        $menuUrl = '/smoke-import-menu-' . $suffix;
        $content = json_encode([
            'time' => 0,
            'blocks' => [['type' => 'paragraph', 'data' => ['text' => $bodyText]]],
        ], JSON_UNESCAPED_UNICODE);

        $payload = [
            'meta' => ['format' => ContentImport::FORMAT, 'format_version' => 2],
            'entries' => [[
                'id' => 9001,
                'type' => 'post',
                'status' => 'published',
                'visibility' => 'public',
                'locale' => 'ru',
                'title' => $title,
                'slug' => $slug,
                'excerpt' => '',
                'content_json' => $content,
                'price' => 0,
                'currency' => 'RUB',
                'published_at' => date('Y-m-d H:i:s', time() - 60),
                'created_at' => date('Y-m-d H:i:s', time() - 120),
                'updated_at' => date('Y-m-d H:i:s', time() - 120),
            ]],
            'menu' => [[
                'menu' => 'main',
                'label' => 'Smoke import menu ' . $suffix,
                'url' => $menuUrl,
                'target' => '_self',
                'sort_order' => 100,
                'is_active' => 1,
            ]],
        ];

        $client = self::$app->client();
        $client->login();
        $importPage = $client->get('/admin/import');
        $this->assertSame(200, $importPage['status']);
        $csrf = $client->csrf($importPage['body']);
        $this->assertNotSame('', $csrf);

        $result = $client->postMultipart('/admin/import/export', ['csrf' => $csrf], [
            'export_file' => [
                'name' => 'smoke-import-' . $suffix . '.json',
                'type' => 'application/json',
                'content' => (string) json_encode($payload, JSON_UNESCAPED_UNICODE),
            ],
        ]);
        $this->assertSame(302, $result['status'], $result['body']);

        $row = $pdo->query('SELECT id, title, status, visibility, content_json FROM entries WHERE slug = ' . $pdo->quote($slug))->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame($title, $row['title']);
        $this->assertSame('published', $row['status']);
        $this->assertSame('public', $row['visibility']);
        $this->assertStringContainsString($bodyText, (string) $row['content_json']);

        $public = self::$app->client()->get('/' . $slug);
        $this->assertSame(200, $public['status']);
        $this->assertStringContainsString($title, $public['body']);
        $this->assertStringContainsString($bodyText, $public['body']);

        $menuCount = (int) $pdo->query(
            'SELECT COUNT(*) FROM menu_items WHERE menu = \'main\' AND url = ' . $pdo->quote($menuUrl)
        )->fetchColumn();
        $this->assertSame(1, $menuCount);
    }

    public function testAdminAccessAndCsrfSmoke(): void
    {
        $pdo = self::$app->pdo();
        $suffix = bin2hex(random_bytes(4));

        $guest = self::$app->client();
        $guestResult = $guest->request('/admin/entries', null, false);
        $this->assertSame(302, $guestResult['status']);
        $this->assertStringContainsString('/login', $guestResult['location']);

        $editorEmail = 'smoke-editor-' . $suffix . '@it-example.test';
        $pdo->prepare(
            "INSERT INTO users (username, email, password, role, is_active, email_verified_at, created_at, updated_at)
             VALUES (?, ?, ?, 'editor', 1, NOW(), NOW(), NOW())"
        )->execute(['smokeeditor-' . $suffix, $editorEmail, password_hash('SmokePass-2026-qa', PASSWORD_DEFAULT)]);

        $editor = self::$app->client();
        $this->assertTrue($editor->loginAs($editorEmail, 'SmokePass-2026-qa'));
        $this->assertSame(200, $editor->get('/admin/entries')['status']);
        $this->assertSame(403, $editor->request('/admin/settings', null, false)['status']);
        $this->assertSame(403, $editor->request('/admin/users', null, false)['status']);

        $admin = self::$app->client();
        $admin->login();
        $this->assertSame(200, $admin->request('/admin/settings', null, false)['status']);

        $slug = 'smoke-csrf-' . $suffix;
        $noCsrf = $admin->request('/admin/entries', [
            'title' => 'Smoke CSRF post',
            'slug' => $slug,
            'status' => 'draft',
            'excerpt' => '',
            'content_json' => '{"time":0,"blocks":[{"type":"paragraph","data":{"text":"CSRF"}}]}',
        ], false);
        $this->assertSame(302, $noCsrf['status']);
        $this->assertSame(0, (int) $pdo->query(
            'SELECT COUNT(*) FROM entries WHERE slug = ' . $pdo->quote($slug)
        )->fetchColumn());
    }

    public function testThemeSharedSectionsRender(): void
    {
        $pdo = self::$app->pdo();
        $adminId = (int) $pdo->query("SELECT id FROM users WHERE email = " . $pdo->quote(self::$app->email))->fetchColumn();
        $this->assertGreaterThan(0, $adminId);
        $originalTheme = (string) $pdo->query(
            "SELECT setting_value FROM settings WHERE setting_key = 'site.theme'"
        )->fetchColumn();
        if ($originalTheme === '') {
            $originalTheme = 'default';
        }

        $suffix = bin2hex(random_bytes(4));
        $slug = 'smoke-shared-page-' . $suffix;
        $title = 'Smoke shared page ' . $suffix;
        $content = json_encode([
            'time' => 0,
            'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Shared section content']]],
        ], JSON_UNESCAPED_UNICODE);
        $pdo->prepare(
            "INSERT INTO entries (type, status, title, slug, content_json, author_id, published_at, created_at, updated_at)
             VALUES ('page', 'published', ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 1 MINUTE), NOW(), NOW())"
        )->execute([$title, $slug, $content, $adminId]);

        $client = self::$app->client();
        $client->login();
        $adminUsername = (string) $pdo->query('SELECT username FROM users WHERE id = ' . $adminId)->fetchColumn();
        $categorySlug = 'smoke-shared-cat-' . $suffix;
        $tagSlug = 'smoke-shared-tag-' . $suffix;
        $taxonomy = $pdo->prepare(
            'INSERT INTO taxonomies (taxonomy, locale, name, slug, created_at) VALUES (?, ?, ?, ?, NOW())'
        );
        $taxonomy->execute(['category', 'ru', 'Smoke shared category ' . $suffix, $categorySlug]);
        $taxonomy->execute(['tag', 'ru', 'Smoke shared tag ' . $suffix, $tagSlug]);

        try {
            foreach (['medium', 'minimal'] as $theme) {
                $themesPage = $client->get('/admin/themes');
                $this->assertSame(200, $themesPage['status']);
                $activated = $client->request('/admin/themes/activate', [
                    'csrf' => $client->csrf($themesPage['body']),
                    'slug' => $theme,
                ], false);
                $this->assertSame(302, $activated['status'], $theme);

                $contact = self::$app->client()->get('/contact');
                $this->assertSame(200, $contact['status'], $theme . ': contact');
                $this->assertStringContainsString('name="message"', $contact['body'], $theme . ': contact');
                $subscribe = self::$app->client()->get('/subscribe');
                $this->assertSame(200, $subscribe['status'], $theme . ': subscribe');
                $this->assertStringContainsString('RSS 2.0', $subscribe['body'], $theme . ': subscribe');
                $page = self::$app->client()->get('/' . $slug);
                $this->assertSame(200, $page['status'], $theme . ': page');
                $this->assertStringContainsString($title, $page['body'], $theme . ': page');
                $this->assertStringContainsString('class="article-content"', $page['body'], $theme . ': page');
                foreach ([
                    'archive' => '/archive',
                    'categories' => '/categories',
                    'search' => '/search?q=smoke',
                    'author' => '/author/' . rawurlencode($adminUsername),
                    'category' => '/category/' . rawurlencode($categorySlug),
                    'tag' => '/tag/' . rawurlencode($tagSlug),
                ] as $name => $path) {
                    $response = self::$app->client()->get($path);
                    $this->assertSame(200, $response['status'], $theme . ': ' . $name);
                }
            }
        } finally {
            $restore = $pdo->prepare(
                "INSERT INTO settings (setting_key, setting_value) VALUES ('site.theme', ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
            );
            $restore->execute([$originalTheme]);
        }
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
}
