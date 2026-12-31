<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestApp.php';
require_once __DIR__ . '/Support/TestClient.php';

/**
 * Карточка автора под постом: подписка/отписка и режимы донатов.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
final class AuthorBoxIntegrationTest extends TestCase
{
    private const PASSWORD = 'AuthorBox-2026-qa';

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

            return;
        }

        $pdo = self::$app->pdo();
        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('auth.totp_required_roles','') ON DUPLICATE KEY UPDATE setting_value = ''");
        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('site.theme','habra') ON DUPLICATE KEY UPDATE setting_value = 'habra'");
        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('plugins.enabled','[\"robokassa\"]') ON DUPLICATE KEY UPDATE setting_value = '[\"robokassa\"]'");

        $pluginSettings = [
            'plugin.robokassa.enabled' => '1',
            'plugin.robokassa.login' => 'demo',
            'plugin.robokassa.password1' => 'pass1',
            'plugin.robokassa.password2' => 'pass2',
            'plugin.robokassa.hash_algorithm' => 'md5',
            'plugin.robokassa.currency' => 'RUB',
            'plugin.robokassa.test_mode' => '1',
        ];
        $stmt = $pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        foreach ($pluginSettings as $key => $value) {
            $stmt->execute([$key, $value]);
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
    }

    public function testAuthorBoxSubscriptionAndDonateModes(): void
    {
        $pdo = self::$app->pdo();
        $suffix = bin2hex(random_bytes(4));
        $email = 'box-author-' . $suffix . '@it-example.test';
        $username = 'boxauthor-' . $suffix;
        $slug = 'author-box-' . $suffix;
        $about = 'Коротко об авторе ' . $suffix;

        $pdo->prepare(
            "INSERT INTO users (username, email, password, role, about, is_active, email_verified_at, created_at, updated_at)
             VALUES (?, ?, ?, 'user', ?, 1, NOW(), NOW(), NOW())"
        )->execute([$username, $email, password_hash(self::PASSWORD, PASSWORD_DEFAULT), $about]);
        $authorId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            "INSERT INTO entries (type, status, visibility, title, slug, content_json, author_id, published_at, created_at, updated_at)
             VALUES ('post', 'published', 'public', ?, ?, '{\"time\":0,\"blocks\":[]}', ?, NOW(), NOW(), NOW())"
        )->execute(['Пост с карточкой автора', $slug, $authorId]);

        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('site.donate_mode','author') ON DUPLICATE KEY UPDATE setting_value = 'author'");
        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('site.blog_mode','personal') ON DUPLICATE KEY UPDATE setting_value = 'personal'");

        $client = self::$app->client();
        $client->login();

        $settingsPage = $client->get('/admin/settings?tab=site');
        $this->assertSame(200, $settingsPage['status']);
        $this->assertStringContainsString('name="site_donate_mode"', $settingsPage['body']);
        $saveSettings = $client->request('/admin/settings', [
            'csrf' => $client->csrf($settingsPage['body']),
            'section' => 'site',
            'site_name' => 'Тестовый блог',
            'site_description' => '',
            'posts_per_page' => '10',
            'default_lang' => 'ru',
            'registration_enabled' => '1',
            'site_blog_mode' => 'personal',
            'site_donate_mode' => 'site',
        ], false);
        $this->assertSame(302, $saveSettings['status']);
        $this->assertSame('site', (string) $pdo->query(
            "SELECT setting_value FROM settings WHERE setting_key = 'site.donate_mode'"
        )->fetchColumn());
        $pdo->exec("UPDATE settings SET setting_value = 'author' WHERE setting_key = 'site.donate_mode'");

        // Личный блог: подписка скрыта, работает донат автору/сайту.
        $page = $client->get('/' . $slug);
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('class="h-author-box"', $page['body']);
        $this->assertStringContainsString($about, $page['body']);
        $this->assertStringNotContainsString('/author/' . $username . '/subscribe', $page['body']);
        $this->assertStringContainsString('action="/support/pay"', $page['body']);
        $this->assertStringContainsString('name="author_id" value="' . $authorId . '"', $page['body']);
        $this->assertStringContainsString('name="back" value="/' . $slug . '"', $page['body']);

        $csrf = $client->csrf($page['body']);
        $this->assertNotSame('', $csrf);

        // Режим author: заказ доната привязывается к автору и уходит в Robokassa.
        $donate = $client->request('/support/pay', [
            'csrf' => $csrf,
            'back' => '/' . $slug,
            'amount' => '300',
            'author_id' => (string) $authorId,
        ], false);
        $this->assertSame(302, $donate['status']);
        $this->assertStringContainsString('robokassa', strtolower((string) $donate['location']));

        $order = $pdo->query(
            'SELECT kind, resource_type, resource_id, title, amount
             FROM payment_orders ORDER BY id DESC LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($order);
        $this->assertSame('donation', $order['kind']);
        $this->assertSame('author', $order['resource_type']);
        $this->assertSame($authorId, (int) $order['resource_id']);
        $this->assertStringContainsString($username, (string) $order['title']);
        $this->assertSame(30000, (int) $order['amount']);

        // Режим site: форма остаётся, но author_id в ней не передаётся.
        $pdo->exec("UPDATE settings SET setting_value = 'site' WHERE setting_key = 'site.donate_mode'");
        $sitePage = $client->get('/' . $slug);
        $this->assertStringContainsString('class="h-author-box__donate-form"', $sitePage['body']);
        $this->assertStringNotContainsString('name="author_id" value="' . $authorId . '"', $sitePage['body']);

        // Режим off: форма доната скрыта, а прямой POST отклоняется.
        $pdo->exec("UPDATE settings SET setting_value = 'off' WHERE setting_key = 'site.donate_mode'");
        $offPage = $client->get('/' . $slug);
        $this->assertStringNotContainsString('class="h-author-box__donate"', $offPage['body']);
        $denied = $client->request('/support/pay', [
            'csrf' => $client->csrf($offPage['body']),
            'back' => '/' . $slug,
            'amount' => '300',
            'author_id' => (string) $authorId,
        ], false);
        $this->assertSame(302, $denied['status']);
        $this->assertStringContainsString('donations_disabled', (string) $denied['location']);

        // Коллективный блог: появляется подписка и внешняя ссылка доната автора.
        $donateUrl = 'https://boosty.to/' . $username;
        $pdo->prepare("UPDATE users SET donate_url = ? WHERE id = ?")->execute([$donateUrl, $authorId]);
        $pdo->exec("UPDATE settings SET setting_value = 'collective' WHERE setting_key = 'site.blog_mode'");
        $pdo->exec("UPDATE settings SET setting_value = 'author' WHERE setting_key = 'site.donate_mode'");
        $collectivePage = $client->get('/' . $slug);
        $this->assertStringContainsString('class="h-author-box"', $collectivePage['body']);
        $this->assertStringContainsString('/author/' . $username . '/subscribe', $collectivePage['body']);
        $this->assertStringContainsString($donateUrl, $collectivePage['body']);

        $collectiveCsrf = $client->csrf($collectivePage['body']);
        $subscribed = $client->request('/author/' . $username . '/subscribe', [
            'csrf' => $collectiveCsrf,
            'back' => '/' . $slug,
        ], false);
        $this->assertSame(302, $subscribed['status']);
        $this->assertSame('/' . $slug, $subscribed['location']);

        $adminId = (int) $pdo->query("SELECT id FROM users WHERE email = " . $pdo->quote(self::$app->email))->fetchColumn();
        $this->assertSame(1, (int) $pdo->query(
            "SELECT COUNT(*) FROM subscriptions
             WHERE user_id = $adminId AND target_type = 'author' AND target_id = $authorId"
        )->fetchColumn());

        $afterSubscribe = $client->get('/' . $slug);
        $this->assertStringContainsString('Вы подписаны', $afterSubscribe['body']);

        $unsubscribed = $client->request('/author/' . $username . '/subscribe', [
            'csrf' => $client->csrf($afterSubscribe['body']),
            'back' => '/' . $slug,
        ], false);
        $this->assertSame(302, $unsubscribed['status']);
        $this->assertSame(0, (int) $pdo->query(
            "SELECT COUNT(*) FROM subscriptions
             WHERE user_id = $adminId AND target_type = 'author' AND target_id = $authorId"
        )->fetchColumn());

        // Коллективный блог + донаты проекту: автора ссылка не подменяет
        // общую форму, а в форме нет привязки к автору (D08).
        $pdo->exec("UPDATE settings SET setting_value = 'site' WHERE setting_key = 'site.donate_mode'");
        $collectiveSite = $client->get('/' . $slug);
        $this->assertStringContainsString('class="h-author-box__donate-form"', $collectiveSite['body']);
        $this->assertStringNotContainsString($donateUrl, $collectiveSite['body']);
        $this->assertStringNotContainsString('name="author_id"', $collectiveSite['body']);

        // На странице автора при донатах проекту тоже остаётся только
        // общая форма, без ссылки автора.
        $authorSitePage = $client->get('/author/' . $username);
        $this->assertSame(200, $authorSitePage['status']);
        $this->assertStringContainsString('action="/support/pay"', $authorSitePage['body']);
        $this->assertStringNotContainsString($donateUrl, $authorSitePage['body']);

        // Коллективный блог + донаты автору: только ссылка автора, без
        // дублирующей формы проекта.
        $pdo->exec("UPDATE settings SET setting_value = 'author' WHERE setting_key = 'site.donate_mode'");
        $collectiveAuthor = $client->get('/' . $slug);
        $this->assertStringContainsString($donateUrl, $collectiveAuthor['body']);
        $this->assertStringNotContainsString('class="h-author-box__donate-form"', $collectiveAuthor['body']);

        $authorAuthorPage = $client->get('/author/' . $username);
        $this->assertSame(200, $authorAuthorPage['status']);
        $this->assertStringContainsString($donateUrl, $authorAuthorPage['body']);
        $this->assertStringNotContainsString('action="/support/pay"', $authorAuthorPage['body']);

        // В коллективном режиме цена платной статьи не показывается в форме:
        // сервер её игнорирует и сохраняет прежнее значение (D07).
        $pdo->exec("UPDATE settings SET setting_value = 'collective' WHERE setting_key = 'site.blog_mode'");
        $collectiveCreate = $client->get('/admin/entries/create');
        $this->assertSame(200, $collectiveCreate['status']);
        $this->assertStringNotContainsString('name="price"', $collectiveCreate['body']);

        $pdo->exec("UPDATE settings SET setting_value = 'personal' WHERE setting_key = 'site.blog_mode'");
        $personalCreate = $client->get('/admin/entries/create');
        $this->assertSame(200, $personalCreate['status']);
        $this->assertStringContainsString('name="price"', $personalCreate['body']);
    }
}
