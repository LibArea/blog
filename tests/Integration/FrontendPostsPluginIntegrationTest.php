<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestApp.php';
require_once __DIR__ . '/Support/TestClient.php';

/**
 * Плагин «Публикация с фронта» на реальном сервере: активация через админку, форма /publish,
 * сохранение черновика и публикация записи с рубрикой, тегами и историей версий.
 *
 * База рабочего сайта не используется: TestApp создаёт отдельную временную БД.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
final class FrontendPostsPluginIntegrationTest extends TestCase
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

            $client = self::$app->client();
            $client->login();

            foreach (['frontend-posts', 'feeds'] as $slug) {
                $page = $client->get('/admin/plugins');
                $result = $client->request('/admin/plugins/activate', [
                    'csrf' => $client->csrf($page['body']),
                    'slug' => $slug,
                ], false);

                if ($result['status'] !== 302) {
                    throw new RuntimeException('Не удалось активировать плагин ' . $slug . ': HTTP ' . $result['status']);
                }
            }
        } catch (Throwable $e) {
            self::$skip = 'Не удалось подготовить тестовый стенд: ' . $e->getMessage();
            self::$app?->stop();
            self::$app = null;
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

            if (!str_starts_with($reason, 'Не удалось подготовить')) {
                $this->markTestSkipped($reason);
            }

            $this->fail($reason);
        }

        self::$app->pdo()->exec("DELETE FROM user_meta WHERE meta_key = 'locale'");

        $this->client = self::$app->client();
        $this->client->login();

        self::$app->pdo()->exec(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('auth.totp_required_roles','')
             ON DUPLICATE KEY UPDATE setting_value = ''"
        );
    }

    public function testPluginIsActivatedWithoutAdminMenuShortcut(): void
    {
        $plugins = $this->client->get('/admin/plugins')['body'];
        $this->assertStringContainsString('Публикация с фронта', $plugins);
        $this->assertStringContainsString('href="/admin/plugins/frontend-posts"', $plugins);

        $admin = $this->client->get('/admin')['body'];
        $this->assertStringNotContainsString('href="/publish"', $admin);

        $page = $this->client->get('/publish');
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('id="post-form"', $page['body']);
        $this->assertStringContainsString('id="editorjs"', $page['body']);
        $this->assertStringContainsString('/plugin/frontend-posts/assets/publish.js', $page['body']);
        $this->assertStringContainsString('name="content_json"', $page['body']);
        $this->assertStringContainsString('class="content-shell fp-shell"', $page['body']);
        $this->assertStringNotContainsString('class="h-side"', $page['body'], 'Страница публикации не должна наследовать сайдбар темы');
        $this->assertStringNotContainsString('class="fp-top"', $page['body'], 'У плагина не должно быть собственной шапки');
        $this->assertMatchesRegularExpression('/<header class="(m-header|h-util|site-header|j-header)/', $page['body'], 'Страница публикации должна использовать общую шапку темы');
    }

    /** На /publish остаётся общая шапка активной темы, а не собственная шапка плагина. */
    public function testPublishUsesSharedThemeHeaderInHabra(): void
    {
        $pdo = self::$app->pdo();
        $old = (string) ($pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'site.theme'")->fetchColumn() ?: 'default');
        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('site.theme', 'habra')
            ON DUPLICATE KEY UPDATE setting_value = 'habra'");

        try {
            $page = $this->client->get('/publish');
            $this->assertSame(200, $page['status']);
            $this->assertStringContainsString('class="h-util"', $page['body']);
            $this->assertStringContainsString('class="h-auth-links"', $page['body']);
            $this->assertStringContainsString('h-wrap--single h-wrap--wide', $page['body']);
            $this->assertStringContainsString('page-shell page-shell--single page-shell--wide', $page['body']);
            $this->assertStringNotContainsString('class="fp-top"', $page['body']);
            $this->assertStringNotContainsString('class="h-side"', $page['body']);
            $this->assertStringContainsString('id="post-form"', $page['body']);

            $list = $this->client->get('/feeds/my-posts');
            $this->assertSame(200, $list['status']);
            $this->assertStringContainsString('class="h-util"', $list['body']);
            $this->assertStringContainsString('h-wrap--single h-wrap--wide', $list['body']);
            $this->assertStringContainsString('page-shell page-shell--single page-shell--wide', $list['body']);
            $this->assertStringNotContainsString('class="fp-top"', $list['body']);
        } finally {
            $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('site.theme', ?)
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$old]);
        }
    }

    public function testHomeHeaderLinkPointsToPublishWhenPluginActive(): void
    {
        $home = $this->client->get('/')['body'];

        $this->assertStringContainsString('href="/publish"', $home);
        $this->assertStringContainsString('aria-label="Новый пост"', $home);
        $this->assertStringNotContainsString('href="/admin/entries/create"', $home);
    }

    public function testGuestHomeHasNoNewPostLink(): void
    {
        $guest = self::$app->client();
        $home = $guest->get('/')['body'];

        $this->assertStringNotContainsString('href="/publish"', $home);
        $this->assertStringNotContainsString('aria-label="Новый пост"', $home);
        $this->assertStringNotContainsString('href="/admin/entries/create"', $home);
    }

    public function testGuestSeesLoginInvitationInsteadOfForm(): void
    {
        $guest = self::$app->client();
        $result = $guest->get('/publish');

        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('Войдите, чтобы опубликовать статью', $result['body']);
        $this->assertStringNotContainsString('id="post-form"', $result['body']);
    }

    public function testPublishPageUsesPluginLangFiles(): void
    {
        $ru = $this->client->get('/publish');
        $this->assertSame(200, $ru['status']);
        $this->assertStringContainsString('Публикация с фронта', $ru['body']);
        $this->assertStringContainsString('Сохранить запись', $ru['body']);

        $enClient = self::$app->client();
        $enClient->login();
        $enClient->get('/lang/en');
        $en = $enClient->get('/publish');

        $this->assertSame(200, $en['status']);
        $this->assertStringContainsString('Publish from the front end', $en['body']);
        $this->assertStringContainsString('Save post', $en['body']);
        $this->assertStringNotContainsString('Публикация с фронта', $en['body']);

        $enClient->get('/lang/ru');
    }

    public function testPluginAssetsAreServed(): void
    {
        $css = $this->client->get('/plugin/frontend-posts/assets/publish.css');
        $this->assertSame(200, $css['status']);
        $this->assertStringContainsString('text/css', $css['headers']['content-type'] ?? '');

        $js = $this->client->get('/plugin/frontend-posts/assets/publish.js');
        $this->assertSame(200, $js['status']);
        $this->assertStringContainsString('javascript', $js['headers']['content-type'] ?? '');
        $this->assertStringNotContainsString('</html>', $js['body'], 'Отладочная панель не должна дописываться к JS-ассету');
        $this->assertStringEndsWith('})();', trim($js['body']));
        $this->assertStringContainsString('CspNonce', $js['body']);
    }

    public function testNestedPluginAssetsAndCspNonceHelper(): void
    {
        $assets = self::$app->dir . '/plugins/frontend-posts/assets';
        @mkdir($assets . '/js/modules', 0775, true);
        @mkdir($assets . '/fonts/inter', 0775, true);
        @mkdir($assets . '/img/deep/level/one/two', 0775, true);
        file_put_contents($assets . '/js/modules/nested.js', "export const nested = true;\n");
        file_put_contents($assets . '/fonts/inter/demo.woff2', "wOF2demo");
        file_put_contents($assets . '/img/deep/level/one/two/pixel.png', base64_decode('iVBORw0KGgo=') ?: '');

        $js = $this->client->get('/plugin/frontend-posts/assets/js/modules/nested.js');
        $this->assertSame(200, $js['status']);
        $this->assertStringContainsString('javascript', $js['headers']['content-type'] ?? '');
        $this->assertStringContainsString('export const nested = true;', $js['body']);
        $this->assertStringContainsString('immutable', $js['headers']['cache-control'] ?? '');

        $font = $this->client->get('/plugin/frontend-posts/assets/fonts/inter/demo.woff2');
        $this->assertSame(200, $font['status']);
        $this->assertStringContainsString('font/woff2', $font['headers']['content-type'] ?? '');

        $img = $this->client->get('/plugin/frontend-posts/assets/img/deep/level/one/two/pixel.png');
        $this->assertSame(200, $img['status']);
        $this->assertStringContainsString('image/png', $img['headers']['content-type'] ?? '');

        $traversal = $this->client->get('/plugin/frontend-posts/assets/%2e%2e/plugin.json');
        $this->assertSame(404, $traversal['status']);

        $page = $this->client->get('/publish');
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('<meta name="csp-nonce" content="', $page['body']);
        $this->assertStringContainsString('/assets/js/csp-nonce.js', $page['body']);
        $this->assertStringContainsString('data-csp-nonce="', $page['body']);

        if (preg_match('/<meta name="csp-nonce" content="([^"]+)"/', $page['body'], $m) === 1) {
            $this->assertStringContainsString("'nonce-" . $m[1] . "'", $page['headers']['content-security-policy'] ?? '');
        } else {
            $this->fail('В шаблоне публикации нет meta csp-nonce');
        }
    }

    public function testPublishesPostFromFrontEndWithTaxonomiesAndRevision(): void
    {
        $pdo = self::$app->pdo();
        $page = $this->client->get('/publish')['body'];
        $csrf = $this->client->csrf($page);
        $this->assertNotSame('', $csrf);

        $slug = 'frontend-post-' . bin2hex(random_bytes(3));
        $categoryId = (int) $pdo->query(
            "SELECT id FROM taxonomies WHERE taxonomy = 'category' ORDER BY id LIMIT 1"
        )->fetchColumn();

        $content = json_encode([
            'time' => time(),
            'blocks' => [
                ['type' => 'header', 'data' => ['text' => 'Подзаголовок с фронта', 'level' => 2]],
                ['type' => 'paragraph', 'data' => ['text' => 'Текст статьи <script>alert(1)</script> с фронта']],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $result = $this->client->request('/publish', [
            'csrf' => $csrf,
            'title' => 'Фронтовая статья',
            'slug' => $slug,
            'excerpt' => 'Краткий анонс',
            'status' => 'published',
            'category_id' => $categoryId > 0 ? (string) $categoryId : '',
            'tags' => 'фронт, php',
            'content_json' => $content,
        ], false);

        $this->assertSame(302, $result['status']);
        $this->assertSame('/' . $slug, parse_url((string) $result['location'], PHP_URL_PATH));

        $stmt = $pdo->prepare('SELECT id, type, status, author_id, title, excerpt, content_json FROM entries WHERE slug = ? LIMIT 1');
        $stmt->execute([$slug]);
        $post = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray($post);
        $this->assertSame('post', $post['type']);
        $this->assertSame('published', $post['status']);
        $this->assertSame(1, (int) $post['author_id']);
        $this->assertSame('Фронтовая статья', $post['title']);
        $this->assertSame('Краткий анонс', $post['excerpt']);
        $this->assertStringContainsString('Текст статьи', (string) $post['content_json']);
        $this->assertStringContainsString('Подзаголовок с фронта', (string) $post['content_json']);

        $revisions = (int) $pdo->query('SELECT COUNT(*) FROM entry_revisions WHERE entry_id = ' . (int) $post['id'])->fetchColumn();
        $this->assertGreaterThanOrEqual(1, $revisions);

        $relationships = (int) $pdo->query(
            'SELECT COUNT(*) FROM term_relationships WHERE entry_id = ' . (int) $post['id']
        )->fetchColumn();
        $this->assertGreaterThanOrEqual(2, $relationships);

        $public = $this->client->get('/' . $slug);
        $this->assertSame(200, $public['status']);
        $this->assertStringContainsString('Фронтовая статья', $public['body']);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $public['body']);
        $this->assertStringContainsString('Текст статьи', $public['body']);
        $this->assertStringContainsString('href="/publish/edit/' . (int) $post['id'] . '"', $public['body']);
        $this->assertStringNotContainsString('href="/admin/entries/' . (int) $post['id'] . '/edit"', $public['body']);

        $home = $this->client->get('/?sort=latest');
        $this->assertSame(200, $home['status']);
        $this->assertStringContainsString('class="fp-card-edit" href="/publish/edit/' . (int) $post['id'] . '"', $home['body']);

        $guestHome = self::$app->client()->get('/');
        $this->assertStringNotContainsString('/publish/edit/' . (int) $post['id'], $guestHome['body']);
    }

    public function testDraftIsSavedAndListedForAuthor(): void
    {
        $pdo = self::$app->pdo();
        $csrf = $this->client->csrf($this->client->get('/publish')['body']);
        $slug = 'frontend-draft-' . bin2hex(random_bytes(3));
        $title = 'Черновик с фронта ' . bin2hex(random_bytes(2));

        $result = $this->client->request('/publish', [
            'csrf' => $csrf,
            'title' => $title,
            'slug' => $slug,
            'excerpt' => '',
            'status' => 'draft',
            'category_id' => '',
            'tags' => '',
            'content_json' => json_encode([
                'time' => time(),
                'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Текст черновика']]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ], false);

        $this->assertSame(302, $result['status']);
        $this->assertSame(1, preg_match('#/publish/edit/(\d+)\?saved=1#', (string) $result['location'], $match));
        $editId = (int) $match[1];

        $edit = $this->client->get('/publish/edit/' . $editId);
        $this->assertSame(200, $edit['status']);
        $this->assertStringContainsString('Черновик сохранён', $edit['body']);
        $this->assertStringContainsString('Текст черновика', $edit['body']);
        $this->assertStringNotContainsString('fp-my', $edit['body']);

        $stmt = $pdo->prepare('SELECT id, status FROM entries WHERE slug = ? LIMIT 1');
        $stmt->execute([$slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame($editId, (int) $row['id']);
        $this->assertSame('draft', $row['status']);

        $myPosts = $this->client->get('/feeds/my-posts');
        $this->assertSame(200, $myPosts['status']);
        $this->assertStringContainsString($title, $myPosts['body']);

        $public = $this->client->get('/' . $slug);
        $this->assertSame(404, $public['status']);
    }

    public function testEditsPostFromFrontEndAndRemembersOldSlug(): void
    {
        $pdo = self::$app->pdo();
        $slug = 'frontend-editable-' . bin2hex(random_bytes(3));
        $title = 'Запись для правки ' . bin2hex(random_bytes(2));
        $create = $this->client->post('/publish', [
            'csrf' => $this->client->csrf($this->client->get('/publish')['body']),
            'title' => $title,
            'slug' => $slug,
            'excerpt' => 'Старый анонс',
            'status' => 'draft',
            'category_id' => '',
            'tags' => 'старый',
            'content_json' => json_encode([
                'time' => time(),
                'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Старый текст']]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        $this->assertSame(200, $create['status']);
        $stmt = $pdo->prepare('SELECT id, version FROM entries WHERE slug = ? LIMIT 1');
        $stmt->execute([$slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $id = (int) $row['id'];

        $edit = $this->client->get('/publish/edit/' . $id);
        $this->assertSame(200, $edit['status']);
        $this->assertStringContainsString('action="/publish/edit/' . $id . '"', $edit['body']);
        $this->assertStringContainsString('name="version" value="' . (int) $row['version'] . '"', $edit['body']);
        $this->assertStringContainsString('value="' . $title . '"', $edit['body']);
        $this->assertStringContainsString('Старый текст', $edit['body']);
        $this->assertStringContainsString('href="/publish"', $edit['body']);

        $csrf = $this->client->csrf($edit['body']);
        $newSlug = 'frontend-edited-' . bin2hex(random_bytes(3));
        $update = $this->client->post('/publish/edit/' . $id, [
            'csrf' => $csrf,
            'version' => (string) (int) $row['version'],
            'title' => 'Обновлённая статья',
            'slug' => $newSlug,
            'excerpt' => 'Новый анонс',
            'status' => 'published',
            'category_id' => '',
            'tags' => 'новый, фронт',
            'content_json' => json_encode([
                'time' => time(),
                'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Обновлённый текст']]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        $this->assertSame(200, $update['status']);
        $this->assertStringContainsString('Изменения сохранены', $update['body']);
        $this->assertStringContainsString('href="/' . $newSlug . '"', $update['body']);

        $stmt = $pdo->prepare('SELECT title, slug, status, excerpt, content_json, version FROM entries WHERE id = ?');
        $stmt->execute([$id]);
        $saved = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($saved);
        $this->assertSame('Обновлённая статья', $saved['title']);
        $this->assertSame($newSlug, $saved['slug']);
        $this->assertSame('published', $saved['status']);
        $this->assertSame('Новый анонс', $saved['excerpt']);
        $this->assertStringContainsString('Обновлённый текст', (string) $saved['content_json']);
        $this->assertGreaterThan((int) $row['version'], (int) $saved['version']);

        $revisions = (int) $pdo->query('SELECT COUNT(*) FROM entry_revisions WHERE entry_id = ' . $id)->fetchColumn();
        $this->assertGreaterThanOrEqual(2, $revisions);

        $oldUrl = $this->client->request('/' . $slug, null, false);
        $this->assertSame(301, $oldUrl['status']);
        $this->assertStringContainsString('/' . $newSlug, $oldUrl['location']);

        $stale = $this->client->post('/publish/edit/' . $id, [
            'csrf' => $this->client->csrf($this->client->get('/publish/edit/' . $id)['body']),
            'version' => (string) (int) $row['version'],
            'title' => 'Устаревшая правка',
            'slug' => $newSlug,
            'excerpt' => '',
            'status' => 'draft',
            'category_id' => '',
            'tags' => '',
            'content_json' => json_encode([
                'time' => time(),
                'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Устаревший текст']]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $this->assertSame(200, $stale['status']);
        $this->assertStringContainsString('Запись уже изменена в другом месте', $stale['body']);
        $this->assertSame(
            'Обновлённая статья',
            $pdo->query('SELECT title FROM entries WHERE id = ' . $id)->fetchColumn()
        );

        $guest = self::$app->client();
        $guestEdit = $guest->get('/publish/edit/' . $id);
        $this->assertSame(200, $guestEdit['status']);
        $this->assertStringNotContainsString('id="post-form"', $guestEdit['body']);
    }

    public function testFrontEndEditPreservesPriceAndCurrency(): void
    {
        $pdo = self::$app->pdo();
        $slug = 'frontend-paid-' . bin2hex(random_bytes(3));
        $create = $this->client->post('/publish', [
            'csrf' => $this->client->csrf($this->client->get('/publish')['body']),
            'title' => 'Платная запись',
            'slug' => $slug,
            'excerpt' => 'Анонс',
            'status' => 'published',
            'category_id' => '',
            'tags' => '',
            'content_json' => json_encode([
                'time' => time(),
                'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Текст']]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $this->assertSame(200, $create['status']);

        $id = (int) $pdo->query("SELECT id FROM entries WHERE slug = '" . $slug . "'")->fetchColumn();
        $this->assertGreaterThan(0, $id);
        $pdo->prepare('UPDATE entries SET price = ?, currency = ? WHERE id = ?')->execute([29900, 'USD', $id]);

        $edit = $this->client->get('/publish/edit/' . $id);
        $version = (int) $pdo->query('SELECT version FROM entries WHERE id = ' . $id)->fetchColumn();
        $update = $this->client->post('/publish/edit/' . $id, [
            'csrf' => $this->client->csrf($edit['body']),
            'version' => (string) $version,
            'title' => 'Платная запись после правки',
            'slug' => $slug,
            'excerpt' => 'Анонс',
            'status' => 'published',
            'category_id' => '',
            'tags' => '',
            'content_json' => json_encode([
                'time' => time(),
                'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Новый текст']]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $this->assertSame(200, $update['status']);
        $this->assertStringContainsString('Изменения сохранены', $update['body']);

        $saved = $pdo->query('SELECT status, price, currency FROM entries WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($saved);
        $this->assertSame('published', $saved['status']);
        $this->assertSame(29900, (int) $saved['price']);
        $this->assertSame('USD', $saved['currency']);

        // Явный price=0 в админке по-прежнему снимает плату.
        $adminPage = $this->client->get('/admin/entries/' . $id . '/edit');
        $adminVersion = (int) $pdo->query('SELECT version FROM entries WHERE id = ' . $id)->fetchColumn();
        $adminUpdate = $this->client->post('/admin/entries/' . $id, [
            'csrf' => $this->client->csrf($adminPage['body']),
            'version' => (string) $adminVersion,
            'title' => 'Платная запись после правки',
            'slug' => $slug,
            'status' => 'published',
            'excerpt' => 'Анонс',
            'content_json' => json_encode([
                'time' => time(),
                'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Новый текст']]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'price' => '',
            'currency' => 'RUB',
        ]);
        $this->assertSame(200, $adminUpdate['status']);

        $cleared = $pdo->query('SELECT status, price, currency FROM entries WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($cleared);
        $this->assertSame('published', $cleared['status']);
        $this->assertSame(0, (int) $cleared['price']);
        $this->assertSame('RUB', $cleared['currency']);
    }

    public function testPublishFormHasTagSuggestions(): void
    {
        $page = $this->client->get('/publish');
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('data-tags-autocomplete', $page['body']);
        $this->assertStringContainsString('data-fetch-url="/publish/tags-suggest"', $page['body']);
        $this->assertStringContainsString('/assets/js/admin-tags.js', $page['body']);

        $pdo = self::$app->pdo();
        $suffix = bin2hex(random_bytes(3));
        $name = 'тег-подсказка-' . $suffix;
        $stmt = $pdo->prepare(
            "INSERT INTO taxonomies (taxonomy, locale, translation_group, name, slug)
             VALUES ('tag', 'ru', ?, ?, ?)"
        );
        $stmt->execute([bin2hex(random_bytes(8)), $name, 'tag-suggest-' . $suffix]);
        $tagId = (int) $pdo->lastInsertId();

        try {
            $found = $this->client->get('/publish/tags-suggest?q=' . rawurlencode($suffix));
            $this->assertSame(200, $found['status']);
            $data = json_decode($found['body'], true);
            $this->assertIsArray($data);
            $names = array_column($data['items'] ?? [], 'name');
            $this->assertContains($name, $names);

            $guest = self::$app->client();
            $denied = $guest->get('/publish/tags-suggest?q=' . rawurlencode($suffix));
            $this->assertSame(403, $denied['status']);
            $this->assertSame(['items' => []], json_decode($denied['body'], true));
        } finally {
            $pdo->exec('DELETE FROM taxonomies WHERE id = ' . $tagId);
        }
    }

    public function testPublishFormHasCoauthorPickerAndSavesCoauthors(): void
    {
        $pdo = self::$app->pdo();
        $suffix = bin2hex(random_bytes(3));
        $username = 'coauthor-' . $suffix;
        $stmt = $pdo->prepare(
            "INSERT INTO users (username, email, password, role, is_active, email_verified_at, created_at, updated_at)
             VALUES (?, ?, ?, 'editor', 1, NOW(), NOW(), NOW())"
        );
        $stmt->execute([$username, $username . '@example.com', password_hash('CoauthorPass-2026!', PASSWORD_DEFAULT)]);
        $coauthorId = (int) $pdo->lastInsertId();

        $slug = 'frontend-coauthor-' . $suffix;
        $postId = 0;

        try {
            $page = $this->client->get('/publish');
            $this->assertSame(200, $page['status']);
            $this->assertStringContainsString('data-coauthors', $page['body']);
            $this->assertStringContainsString('name="co_authors[]"', $page['body']);
            $this->assertStringContainsString('data-suggest-url="/publish/coauthors-suggest"', $page['body']);
            $this->assertStringContainsString('/assets/js/coauthors.js', $page['body']);
            $this->assertStringContainsString($username, $page['body']);

            $found = $this->client->get('/publish/coauthors-suggest?q=' . rawurlencode($suffix));
            $this->assertSame(200, $found['status']);
            $data = json_decode($found['body'], true);
            $this->assertIsArray($data);
            $this->assertContains($username, array_column($data['items'] ?? [], 'username'));

            $guest = self::$app->client();
            $denied = $guest->get('/publish/coauthors-suggest?q=' . rawurlencode($suffix));
            $this->assertSame(403, $denied['status']);
            $this->assertSame(['items' => []], json_decode($denied['body'], true));

            $csrf = $this->client->csrf($page['body']);
            $content = json_encode([
                'time' => time(),
                'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Текст заметки с соавтором']]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $created = $this->client->post('/publish', [
                'csrf' => $csrf,
                'title' => 'Запись с соавтором ' . $suffix,
                'slug' => $slug,
                'status' => 'draft',
                'content_json' => $content,
                'co_authors' => [(string) $coauthorId, '1', '999999'],
            ]);
            $this->assertSame(200, $created['status']);

            $post = $pdo->query("SELECT id, author_id FROM entries WHERE slug = " . $pdo->quote($slug) . ' LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            $this->assertIsArray($post);
            $postId = (int) $post['id'];
            $this->assertSame(1, (int) $post['author_id']);

            $saved = $pdo->query('SELECT user_id, role FROM entry_authors WHERE entry_id = ' . $postId)->fetchAll(PDO::FETCH_ASSOC);
            $this->assertCount(1, $saved, 'Владелец и несуществующие id не должны попадать в соавторы');
            $this->assertSame($coauthorId, (int) $saved[0]['user_id']);
            $this->assertSame('coauthor', $saved[0]['role']);

            $edit = $this->client->get('/publish/edit/' . $postId);
            $this->assertSame(200, $edit['status']);
            $this->assertStringContainsString('<option value="' . $coauthorId . '" selected>', $edit['body']);

            $csrf = $this->client->csrf($edit['body']);
            $updated = $this->client->post('/publish/edit/' . $postId, [
                'csrf' => $csrf,
                'version' => '1',
                'title' => 'Запись без соавтора ' . $suffix,
                'slug' => $slug,
                'status' => 'draft',
                'content_json' => $content,
            ]);
            $this->assertSame(200, $updated['status']);
            $left = (int) $pdo->query('SELECT COUNT(*) FROM entry_authors WHERE entry_id = ' . $postId)->fetchColumn();
            $this->assertSame(0, $left, 'Снятый соавтор должен удаляться из записи');
        } finally {
            if ($postId > 0) {
                $pdo->exec('DELETE FROM entry_authors WHERE entry_id = ' . $postId);
                $pdo->exec('DELETE FROM entries WHERE id = ' . $postId);
            }
            $pdo->exec('DELETE FROM users WHERE id = ' . $coauthorId);
        }
    }

    public function testPublishFormSavesPricePinnedAndClosedComments(): void
    {
        $pdo = self::$app->pdo();
        $suffix = bin2hex(random_bytes(3));
        $slug = 'frontend-paid-' . $suffix;
        $postId = 0;

        try {
            $page = $this->client->get('/publish');
            $this->assertSame(200, $page['status']);
            $this->assertStringContainsString('name="price"', $page['body']);
            $this->assertStringContainsString('name="currency"', $page['body']);
            $this->assertStringContainsString('name="is_pinned"', $page['body']);
            $this->assertStringContainsString('name="comments_closed"', $page['body']);

            $csrf = $this->client->csrf($page['body']);
            $content = json_encode([
                'time' => time(),
                'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Платная заметка с фронта']]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $created = $this->client->post('/publish', [
                'csrf' => $csrf,
                'title' => 'Платная запись ' . $suffix,
                'slug' => $slug,
                'status' => 'draft',
                'content_json' => $content,
                'price' => '150.50',
                'currency' => 'USD',
                'is_pinned' => '1',
                'comments_closed' => '1',
            ]);
            $this->assertSame(200, $created['status']);

            $post = $pdo->query("SELECT id, price, currency, is_pinned, comments_closed FROM entries WHERE slug = " . $pdo->quote($slug) . ' LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            $this->assertIsArray($post);
            $postId = (int) $post['id'];
            $this->assertSame(15050, (int) $post['price']);
            $this->assertSame('USD', $post['currency']);
            $this->assertSame(1, (int) $post['is_pinned']);
            $this->assertSame(1, (int) $post['comments_closed']);

            $edit = $this->client->get('/publish/edit/' . $postId);
            $this->assertSame(200, $edit['status']);
            $this->assertStringContainsString('value="150.5"', $edit['body']);
            $this->assertStringContainsString('<option value="USD" selected>', $edit['body']);

            $csrf = $this->client->csrf($edit['body']);
            $updated = $this->client->post('/publish/edit/' . $postId, [
                'csrf' => $csrf,
                'version' => '1',
                'title' => 'Бесплатная запись ' . $suffix,
                'slug' => $slug,
                'status' => 'draft',
                'content_json' => $content,
                'price' => '',
                'currency' => 'RUB',
            ]);
            $this->assertSame(200, $updated['status']);

            $post = $pdo->query('SELECT price, currency, is_pinned, comments_closed FROM entries WHERE id = ' . $postId)->fetch(PDO::FETCH_ASSOC);
            $this->assertIsArray($post);
            $this->assertSame(0, (int) $post['price']);
            $this->assertSame('RUB', $post['currency']);
            $this->assertSame(0, (int) $post['is_pinned']);
            $this->assertSame(0, (int) $post['comments_closed']);
        } finally {
            if ($postId > 0) {
                $pdo->exec('DELETE FROM entry_authors WHERE entry_id = ' . $postId);
                $pdo->exec('DELETE FROM entries WHERE id = ' . $postId);
            }
        }
    }

    public function testPublishFormSavesVisibilityAndPassword(): void
    {
        $pdo = self::$app->pdo();
        $suffix = bin2hex(random_bytes(3));
        $slug = 'frontend-password-' . $suffix;
        $postId = 0;
        $content = json_encode([
            'time' => time(),
            'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Закрытая запись с фронта']]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        try {
            $page = $this->client->get('/publish');
            $this->assertSame(200, $page['status']);
            $this->assertStringContainsString('name="visibility"', $page['body']);
            $this->assertStringContainsString('name="password"', $page['body']);
            $csrf = $this->client->csrf($page['body']);

            $missing = $this->client->post('/publish', [
                'csrf' => $csrf,
                'title' => 'Закрытая без пароля ' . $suffix,
                'slug' => $slug,
                'status' => 'draft',
                'content_json' => $content,
                'visibility' => 'password',
            ]);
            $this->assertSame(200, $missing['status']);
            $this->assertStringContainsString('задайте пароль', $missing['body']);
            $count = (int) $pdo->query("SELECT COUNT(*) FROM entries WHERE slug = " . $pdo->quote($slug))->fetchColumn();
            $this->assertSame(0, $count);

            $created = $this->client->post('/publish', [
                'csrf' => $csrf,
                'title' => 'Закрытая запись ' . $suffix,
                'slug' => $slug,
                'status' => 'draft',
                'content_json' => $content,
                'visibility' => 'password',
                'password' => 'Secret-2026!',
            ]);
            $this->assertSame(200, $created['status']);

            $post = $pdo->query("SELECT id, visibility, password_hash FROM entries WHERE slug = " . $pdo->quote($slug) . ' LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            $this->assertIsArray($post);
            $postId = (int) $post['id'];
            $this->assertSame('password', $post['visibility']);
            $this->assertNotSame('Secret-2026!', (string) $post['password_hash']);
            $this->assertTrue(password_verify('Secret-2026!', (string) $post['password_hash']));
            $storedHash = (string) $post['password_hash'];

            $edit = $this->client->get('/publish/edit/' . $postId);
            $this->assertSame(200, $edit['status']);
            $this->assertStringContainsString('name="remove_password"', $edit['body']);
            $this->assertStringContainsString('прежний пароль сохранится', $edit['body']);

            $csrf = $this->client->csrf($edit['body']);
            $kept = $this->client->post('/publish/edit/' . $postId, [
                'csrf' => $csrf,
                'version' => '1',
                'title' => 'Закрытая запись без нового пароля ' . $suffix,
                'slug' => $slug,
                'status' => 'draft',
                'content_json' => $content,
                'visibility' => 'password',
                'password' => '',
            ]);
            $this->assertSame(200, $kept['status']);
            $after = $pdo->query('SELECT visibility, password_hash FROM entries WHERE id = ' . $postId)->fetch(PDO::FETCH_ASSOC);
            $this->assertIsArray($after);
            $this->assertSame('password', $after['visibility']);
            $this->assertSame($storedHash, (string) $after['password_hash']);

            $csrf = $this->client->csrf($kept['body']);
            $opened = $this->client->post('/publish/edit/' . $postId, [
                'csrf' => $csrf,
                'version' => '2',
                'title' => 'Открытая запись ' . $suffix,
                'slug' => $slug,
                'status' => 'draft',
                'content_json' => $content,
                'visibility' => 'public',
            ]);
            $this->assertSame(200, $opened['status']);
            $after = $pdo->query('SELECT visibility, password_hash FROM entries WHERE id = ' . $postId)->fetch(PDO::FETCH_ASSOC);
            $this->assertIsArray($after);
            $this->assertSame('public', $after['visibility']);
            $this->assertNull($after['password_hash']);
        } finally {
            if ($postId > 0) {
                $pdo->exec('DELETE FROM entry_authors WHERE entry_id = ' . $postId);
                $pdo->exec('DELETE FROM entries WHERE id = ' . $postId);
            }
        }
    }

    public function testValidationErrorsAreShownWithoutSaving(): void
    {
        $pdo = self::$app->pdo();
        $before = (int) $pdo->query('SELECT COUNT(*) FROM entries')->fetchColumn();
        $csrf = $this->client->csrf($this->client->get('/publish')['body']);

        $result = $this->client->post('/publish', [
            'csrf' => $csrf,
            'title' => '',
            'slug' => '',
            'excerpt' => '',
            'status' => 'published',
            'category_id' => '',
            'tags' => '',
            'content_json' => '{"time":0,"blocks":[]}',
        ]);

        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('Введите заголовок.', $result['body']);
        $this->assertStringContainsString('Добавьте текст статьи.', $result['body']);
        $this->assertSame($before, (int) $pdo->query('SELECT COUNT(*) FROM entries')->fetchColumn());

        $broken = $this->client->post('/publish', [
            'csrf' => $this->client->csrf($result['body']),
            'title' => 'Битая статья',
            'slug' => '',
            'excerpt' => '',
            'status' => 'draft',
            'category_id' => '',
            'tags' => '',
            'content_json' => '{broken',
        ]);

        $this->assertSame(200, $broken['status']);
        $this->assertStringContainsString('Не удалось прочитать текст статьи', $broken['body']);
        $this->assertSame($before, (int) $pdo->query('SELECT COUNT(*) FROM entries')->fetchColumn());
    }

    public function testMyPostsPageListsAuthorPostsWithPagination(): void
    {
        $pdo = self::$app->pdo();
        $prefix = 'my-posts-' . bin2hex(random_bytes(3));
        $statement = $pdo->prepare(
            'INSERT INTO entries (type, status, title, slug, content_json, author_id, in_sitemap, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 1, 0, NOW(), NOW())'
        );
        $oldestId = 0;
        $newestTitle = '';
        for ($i = 1; $i <= 21; $i++) {
            $title = $prefix . ' #' . $i;
            $statement->execute([
                'post',
                'draft',
                $title,
                $prefix . '-' . $i,
                '{"time":0,"blocks":[{"type":"paragraph","data":{"text":"Текст"}}]}',
            ]);
            if ($i === 1) {
                $oldestId = (int) $pdo->lastInsertId();
            }
            if ($i === 21) {
                $newestTitle = $title;
            }
        }

        $page1 = $this->client->get('/feeds/my-posts');
        $this->assertSame(200, $page1['status']);
        $this->assertStringContainsString('Мои записи', $page1['body']);
        $this->assertStringContainsString($newestTitle, $page1['body']);
        $this->assertStringContainsString('href="/feeds/my-posts?page=2"', $page1['body']);
        $this->assertStringContainsString('href="/publish/edit/', $page1['body']);

        $page2 = $this->client->get('/feeds/my-posts?page=2');
        $this->assertSame(200, $page2['status']);
        $this->assertStringContainsString($prefix . ' #1', $page2['body']);
        $this->assertStringContainsString('Страница 2 из', $page2['body']);
        $this->assertStringContainsString('href="/publish/edit/' . $oldestId . '"', $page2['body']);

        $stats = $this->client->get('/feeds/stats');
        $this->assertSame(200, $stats['status']);
        $this->assertStringContainsString('Статистика', $stats['body']);
        $this->assertStringContainsString('Просмотры', $stats['body']);
        $this->assertStringContainsString('href="/feeds/my-posts"', $stats['body']);
        $this->assertStringContainsString($newestTitle, $stats['body']);
        $this->assertStringContainsString('href="/feeds/stats?page=2"', $stats['body']);

        $guest = self::$app->client()->get('/feeds/my-posts');
        $this->assertSame(200, $guest['status']);
        $this->assertStringContainsString('Войдите, чтобы открыть свои записи', $guest['body']);
        $this->assertStringNotContainsString($newestTitle, $guest['body']);

        $guestStats = self::$app->client()->get('/feeds/stats');
        $this->assertSame(200, $guestStats['status']);
        $this->assertStringContainsString('Войдите, чтобы открыть свои записи', $guestStats['body']);
        $this->assertStringNotContainsString($newestTitle, $guestStats['body']);
    }

    /** Обложка, SEO, отложенная публикация и предпросмотр черновика на фронте. */
    public function testScheduledPostWithSeoCoverAndPreview(): void
    {
        $pdo = self::$app->pdo();
        $csrf = $this->client->csrf($this->client->get('/publish')['body']);

        $upload = $this->client->postMultipart('/media/upload', ['csrf' => $csrf], [
            'file' => ['name' => 'cover.png', 'content' => $this->makePng(), 'type' => 'image/png'],
        ]);
        $uploadJson = json_decode((string) $upload['body'], true);
        $this->assertIsArray($uploadJson, $upload['body']);
        $this->assertSame(1, $uploadJson['success'] ?? 0, $upload['body']);
        $coverId = (int) ($uploadJson['file']['id'] ?? 0);
        $this->assertGreaterThan(0, $coverId);

        $slug = 'frontend-scheduled-' . bin2hex(random_bytes(3));
        $title = 'Отложенная статья ' . bin2hex(random_bytes(2));
        $result = $this->client->post('/publish', [
            'csrf' => $csrf,
            'title' => $title,
            'slug' => $slug,
            'excerpt' => 'Анонс отложенной статьи',
            'status' => 'published',
            'category_id' => '',
            'tags' => 'план',
            'content_json' => json_encode([
                'time' => time(),
                'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Текст отложенной статьи']]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'cover_id' => (string) $coverId,
            'seo_title' => 'SEO заголовок статьи',
            'seo_description' => 'SEO описание статьи',
            'published_at' => date('Y-m-d\TH:i', time() + 86400),
        ]);

        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('Запись запланирована.', $result['body']);

        $stmt = $pdo->prepare('SELECT id, status, cover_id, seo_title, seo_description, published_at FROM entries WHERE slug = ? LIMIT 1');
        $stmt->execute([$slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $id = (int) $row['id'];
        $this->assertSame('published', $row['status']);
        $this->assertSame($coverId, (int) $row['cover_id']);
        $this->assertSame('SEO заголовок статьи', $row['seo_title']);
        $this->assertSame('SEO описание статьи', $row['seo_description']);
        $this->assertGreaterThan(time(), strtotime((string) $row['published_at']));

        $public = $this->client->get('/' . $slug);
        $this->assertSame(404, $public['status']);

        $edit = $this->client->get('/publish/edit/' . $id);
        $this->assertSame(200, $edit['status']);
        $this->assertStringContainsString('value="SEO заголовок статьи"', $edit['body']);
        $this->assertStringContainsString('SEO описание статьи', $edit['body']);
        $this->assertStringContainsString('name="published_at"', $edit['body']);
        $this->assertStringContainsString('name="cover_id" value="' . $coverId . '"', $edit['body']);
        $this->assertStringContainsString('/uploads/', $edit['body']);
        $this->assertMatchesRegularExpression('#href="/preview/' . $id . '/[a-f0-9]+"#', $edit['body']);

        preg_match('#href="(/preview/' . $id . '/[a-f0-9]+)"#', $edit['body'], $m);
        $preview = $this->client->get((string) ($m[1] ?? ''));
        $this->assertSame(200, $preview['status']);
        $this->assertStringContainsString($title, $preview['body']);
        $this->assertStringContainsString('Текст отложенной статьи', $preview['body']);
    }

    /** Правка SEO/обложки и удаление своей записи в корзину. */
    public function testEditSeoAndDeleteOwnPost(): void
    {
        $pdo = self::$app->pdo();
        $csrf = $this->client->csrf($this->client->get('/publish')['body']);
        $title = 'Запись для удаления ' . bin2hex(random_bytes(2));
        $create = $this->client->post('/publish', [
            'csrf' => $csrf,
            'title' => $title,
            'slug' => 'frontend-delete-' . bin2hex(random_bytes(3)),
            'excerpt' => '',
            'status' => 'draft',
            'category_id' => '',
            'tags' => '',
            'content_json' => json_encode([
                'time' => time(),
                'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Текст для удаления']]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $this->assertSame(200, $create['status']);

        $stmt = $pdo->prepare('SELECT id, version FROM entries WHERE title = ? LIMIT 1');
        $stmt->execute([$title]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $id = (int) $row['id'];

        $edit = $this->client->get('/publish/edit/' . $id);
        $this->assertSame(200, $edit['status']);
        $editCsrf = $this->client->csrf($edit['body']);

        $updatedTitle = $title . ' (обновлено)';
        $update = $this->client->post('/publish/edit/' . $id, [
            'csrf' => $editCsrf,
            'version' => (string) (int) $row['version'],
            'title' => $updatedTitle,
            'slug' => 'frontend-delete-' . bin2hex(random_bytes(3)),
            'excerpt' => '',
            'status' => 'draft',
            'category_id' => '',
            'tags' => '',
            'content_json' => json_encode([
                'time' => time(),
                'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Обновлённый текст']]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'seo_title' => 'Новый SEO-заголовок',
            'seo_description' => 'Новое SEO-описание',
            'cover_id' => '',
            'published_at' => '',
        ]);
        $this->assertSame(200, $update['status']);
        $this->assertStringContainsString('Изменения сохранены.', $update['body']);

        $saved = $pdo->query('SELECT title, seo_title, seo_description, cover_id, deleted_at FROM entries WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($saved);
        $this->assertSame($updatedTitle, $saved['title']);
        $this->assertSame('Новый SEO-заголовок', $saved['seo_title']);
        $this->assertSame('Новое SEO-описание', $saved['seo_description']);
        $this->assertNull($saved['cover_id']);
        $this->assertNull($saved['deleted_at']);

        // Гость не может удалить чужую запись.
        $guest = self::$app->client();
        $guest->post('/publish/edit/' . $id . '/delete', []);
        $this->assertNull($pdo->query('SELECT deleted_at FROM entries WHERE id = ' . $id)->fetchColumn() ?: null);

        $delete = $this->client->post('/publish/edit/' . $id . '/delete', ['csrf' => $editCsrf]);
        $this->assertSame(200, $delete['status']);
        $this->assertStringContainsString('Запись перемещена в корзину.', $delete['body']);
        $this->assertStringNotContainsString($updatedTitle, $delete['body']);
        $this->assertNotEmpty($pdo->query('SELECT deleted_at FROM entries WHERE id = ' . $id)->fetchColumn());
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
