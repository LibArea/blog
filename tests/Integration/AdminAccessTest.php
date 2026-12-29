<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestApp.php';
require_once __DIR__ . '/Support/TestClient.php';

/**
 * Доступ к админке по ролям, отказ CSRF, лимит входа и загрузка файлов.
 *
 * Проверяется HTTP-уровень: реальный сервер песочницы и отдельная база.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
final class AdminAccessTest extends TestCase
{
    private const PASSWORD = 'RolePass-2026-qa';

    private static ?TestApp $app = null;
    private static string $skip = '';

    /** @var array<string, TestClient> */
    private array $clients = [];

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

        // Политика 2FA по умолчанию — без обязательных ролей.
        $pdo->exec(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('auth.totp_required_roles','')
             ON DUPLICATE KEY UPDATE setting_value = ''"
        );

        foreach (['user', 'moderator', 'editor'] as $role) {
            $email = $role . '@it-example.test';
            $pdo->prepare('DELETE FROM users WHERE email = ?')->execute([$email]);
            $pdo->prepare(
                'INSERT INTO users (username, email, password, role, is_active, email_verified_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 1, NOW(), NOW(), NOW())'
            )->execute([$role . '-it', $email, password_hash(self::PASSWORD, PASSWORD_DEFAULT), $role]);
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
    }

    /** Коды доступа по ролям: 403 для прямого входа в чужой раздел. */
    public function testRoleAccessMatrix(): void
    {
        $cases = [
            '/admin/comments' => ['user' => 403, 'moderator' => 200, 'editor' => 200, 'admin' => 200],
            '/admin/entries' => ['user' => 403, 'moderator' => 403, 'editor' => 200, 'admin' => 200],
            '/admin/pages' => ['user' => 403, 'moderator' => 403, 'editor' => 403, 'admin' => 200],
            '/admin/media' => ['user' => 403, 'moderator' => 403, 'editor' => 200, 'admin' => 200],
            '/admin/questions' => ['user' => 403, 'moderator' => 403, 'editor' => 200, 'admin' => 200],
            '/admin/settings' => ['user' => 403, 'moderator' => 403, 'editor' => 403, 'admin' => 200],
            '/admin/users' => ['user' => 403, 'moderator' => 403, 'editor' => 403, 'admin' => 200],
        ];

        foreach ($cases as $path => $expected) {
            foreach ($expected as $role => $status) {
                $result = $this->client($role)->request($path, null, false);
                $this->assertSame($status, $result['status'], $role . ' -> ' . $path);
            }
        }
    }

    /** Гость уводится на вход, а не получает 403. */
    public function testGuestIsRedirectedToLogin(): void
    {
        $result = self::$app->client()->request('/admin/users', null, false);

        $this->assertSame(302, $result['status']);
        $this->assertStringContainsString('/login', $result['location']);
    }

    /** Корень панели без прав — редирект в доступный раздел, а не отказ. */
    public function testAdminRootRedirectsUserWithoutRights(): void
    {
        $result = $this->client('user')->request('/admin', null, false);

        $this->assertSame(302, $result['status']);
        $this->assertStringNotContainsString('/login', $result['location']);
    }

    /** POST без CSRF-токена не создаёт запись. */
    public function testAdminPostWithoutCsrfIsRejected(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("DELETE FROM entries WHERE slug = 'csrf-probe'");

        $result = $this->client('admin')->request('/admin/pages', [
            'title' => 'CSRF probe',
            'slug' => 'csrf-probe',
            'status' => 'draft',
            'in_sitemap' => '1',
            'content_json' => '{"blocks":[]}',
        ], false);

        $this->assertSame(302, $result['status']);

        $count = (int) $pdo->query("SELECT COUNT(*) FROM entries WHERE slug = 'csrf-probe'")->fetchColumn();
        $this->assertSame(0, $count, 'запись не должна создаваться без CSRF-токена');
    }

    /** После десяти неудачных попыток вход блокируется сообщением о лимите. */
    public function testLoginRateLimitBlocksAfterTenAttempts(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("DELETE FROM rate_limits WHERE endpoint_action = 'login'");

        try {
            $client = self::$app->client();

            for ($attempt = 1; $attempt <= 11; $attempt++) {
                $page = $client->get('/login')['body'];
                $result = $client->request('/login', [
                    'csrf' => $client->csrf($page),
                    'email' => 'nobody@it-example.test',
                    'password' => 'wrong-' . $attempt,
                ], false);

                $this->assertSame(302, $result['status'], 'попытка ' . $attempt);
            }

            $after = $client->get('/login')['body'];
            $this->assertStringContainsString('Слишком много попыток', $after);
        } finally {
            $pdo->exec("DELETE FROM rate_limits WHERE endpoint_action IN ('login','2fa')");
        }
    }

    /** Тестовый помощник входа не принимает неуспешный/незавершённый вход за успешный. */
    public function testLoginHelperRejectsIncompleteLogin(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("DELETE FROM rate_limits WHERE endpoint_action = 'login'");

        try {
            $client = self::$app->client();
            $this->assertFalse($client->loginAs(self::$app->email, 'WrongPass-2026!'));

            $account = $client->get('/account');
            $this->assertStringNotContainsString('action="/account/profile"', $account['body']);
            $this->assertStringContainsString('action="/login"', $account['body']);
        } finally {
            $pdo->exec("DELETE FROM rate_limits WHERE endpoint_action = 'login'");
        }
    }

    /** SVG со скриптом не принимается как изображение. */
    public function testSvgUploadIsRejected(): void
    {
        $result = $this->upload('evil.svg', 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $this->assertSame(200, $result['status']);
        $this->assertSame(0, $this->json($result)['success'] ?? null);
    }

    /** Полиглот «PNG + PHP» сохраняется как WebP: исполняемого кода в файле нет. */
    public function testPolyglotUploadLosesPhpCode(): void
    {
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();

        $result = $this->upload('poly.png', 'image/png', $png . "<?php echo 'XSS'; ?>");
        $json = $this->json($result);

        $this->assertSame(1, $json['success'] ?? null, (string) ($result['body'] ?? ''));
        $url = (string) ($json['file']['url'] ?? '');
        $this->assertStringEndsWith('.webp', $url);

        // Файл читаем с диска песочницы: статику встроенный сервер отдаёт
        // не всегда (запрос идёт через index.php).
        $stored = (string) @file_get_contents(self::$app->dir . '/public' . $url);

        $this->assertNotSame('', $stored, 'файл должен существовать: ' . $url);
        $this->assertStringStartsWith('RIFF', $stored);
        $this->assertStringNotContainsString('<?php', $stored);
    }

    /** Загрузка без CSRF-токена отклоняется. */
    public function testUploadWithoutCsrfIsRejected(): void
    {
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();

        $result = $this->client('admin')->postMultipart('/admin/media/upload', [], [
            'file' => ['name' => 'ok.png', 'content' => $png, 'type' => 'image/png'],
        ]);

        $this->assertSame(403, $result['status']);
        $this->assertSame(0, $this->json($result)['success'] ?? null);
    }

    /** Файл больше настроенного лимита отклоняется до разбора изображения. */
    public function testHugeUploadIsRejectedByLimit(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('media.max_mb','1')
             ON DUPLICATE KEY UPDATE setting_value = '1'"
        );

        try {
            $image = imagecreatetruecolor(4, 4);
            ob_start();
            imagepng($image);
            // 1,4 МБ: больше лимита приложения (1 МБ), но меньше upload_max_filesize PHP в CI.
            $png = (string) ob_get_clean() . str_repeat("\0", 1400 * 1024);

            $result = $this->upload('huge.png', 'image/png', $png);
            $json = $this->json($result);

            $this->assertSame(0, $json['success'] ?? null);
            $this->assertStringContainsString('1 МБ', (string) ($json['message'] ?? ''));
        } finally {
            $pdo->exec("DELETE FROM settings WHERE setting_key = 'media.max_mb'");
        }
    }

    /** В обзоре модератор не видит ссылок на разделы без прав. */
    public function testModeratorDashboardHidesForbiddenLinks(): void
    {
        $body = $this->client('moderator')->get('/admin')['body'];

        $this->assertStringNotContainsString('/admin/status', $body);
        $this->assertStringNotContainsString('/admin/webmentions', $body);
        $this->assertStringContainsString('/admin/comments', $body);

        $admin = $this->client('admin')->get('/admin')['body'];

        $this->assertStringContainsString('/admin/status', $admin);
    }

    /** Дамп из чужого источника не может управлять сервером или чужими таблицами. */
    public function testRestoreRejectsForeignSql(): void
    {
        $pdo = self::$app->pdo();
        $method = new \ReflectionMethod(\App\Services\Backup\RestoreService::class, 'validateDump');
        $method->setAccessible(true);

        $own = "DROP TABLE IF EXISTS `settings`;\nCREATE TABLE `settings` (`id` int);\nINSERT INTO `settings` VALUES (1);";
        $method->invoke(null, $own, $pdo);
        $this->addToAssertionCount(1);

        foreach ([
            'DROP DATABASE `evil`;',
            "GRANT ALL ON *.* TO 'x'@'%';",
            'INSERT INTO `evil_table` VALUES (1);',
            'SELECT 1;',
        ] as $foreign) {
            $rejected = false;

            try {
                $method->invoke(null, $foreign, $pdo);
            } catch (\RuntimeException) {
                $rejected = true;
            }

            $this->assertTrue($rejected, 'должен быть отказ: ' . $foreign);
        }
    }

    /** Переменные темы отдаются отдельным CSS, а не инлайном. */
    public function testThemeCssEndpoint(): void
    {
        $result = self::$app->client()->get('/theme.css');

        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString(':root{', $result['body']);
        $this->assertSame('text/css; charset=utf-8', $result['headers']['content-type'] ?? '');
    }

    /** CSP для стилей использует nonce, а не 'unsafe-inline'. */
    public function testCspUsesNonceForStyles(): void
    {
        $headers = self::$app->client()->get('/')['headers'];
        $csp = $headers['content-security-policy'] ?? '';

        $this->assertStringContainsString("style-src 'self' 'nonce-", $csp);
    }

    /** Ключи издателей сохраняются из админки, с проверкой отпечатка. */
    public function testPluginTrustedKeysAreSaved(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec("DELETE FROM settings WHERE setting_key IN ('plugins.trusted_keys','plugins.require_signature')");

        $pair = \App\Services\Plugins\PluginSignature::generateKeyPair(2048);
        $keyId = \App\Services\Plugins\PluginSignature::fingerprint($pair['public']);
        $json = (string) json_encode([$keyId => $pair['public']], JSON_UNESCAPED_SLASHES);

        $client = $this->client('admin');
        $page = $client->get('/admin/settings?tab=plugins')['body'];

        $save = $client->request('/admin/settings', [
            'csrf' => $client->csrf($page),
            'section' => 'plugins',
            'plugin_trusted_keys' => $json,
            'plugin_require_signature' => '1',
        ], false);

        $this->assertSame(302, $save['status']);

        $stored = (string) $pdo->query(
            "SELECT setting_value FROM settings WHERE setting_key = 'plugins.trusted_keys'"
        )->fetchColumn();
        $this->assertStringContainsString($keyId, $stored);

        $this->assertSame('1', (string) $pdo->query(
            "SELECT setting_value FROM settings WHERE setting_key = 'plugins.require_signature'"
        )->fetchColumn());

        // Отпечаток не совпадает с ключом — сохранение отклоняется.
        $bad = (string) json_encode(['sha256:wrong' => $pair['public']], JSON_UNESCAPED_SLASHES);
        $page2 = $client->get('/admin/settings?tab=plugins')['body'];

        $client->request('/admin/settings', [
            'csrf' => $client->csrf($page2),
            'section' => 'plugins',
            'plugin_trusted_keys' => $bad,
        ], false);

        $after = $client->get('/admin/settings?tab=plugins')['body'];
        $this->assertStringContainsString('Ключи издателей не сохранены', $after);

        $pdo->exec("DELETE FROM settings WHERE setting_key IN ('plugins.trusted_keys','plugins.require_signature')");
    }

    private function client(string $role): TestClient
    {
        if (isset($this->clients[$role])) {
            return $this->clients[$role];
        }

        $client = self::$app->client();

        $ok = $role === 'admin'
            ? $client->loginAs(self::$app->email, self::$app->password)
            : $client->loginAs($role . '@it-example.test', self::PASSWORD);

        $this->assertTrue($ok, 'вход под ролью ' . $role);

        return $this->clients[$role] = $client;
    }

    /**
     * @return array{status: int, body: string, location: string, headers: array<string, string>}
     */
    private function upload(string $name, string $type, string $content): array
    {
        $client = $this->client('admin');
        $csrf = $client->csrf($client->get('/admin/media')['body']);

        return $client->postMultipart('/admin/media/upload', ['csrf' => $csrf], [
            'file' => ['name' => $name, 'content' => $content, 'type' => $type],
        ]);
    }

    /** @return array<string, mixed> */
    private function json(array $response): array
    {
        $decoded = json_decode((string) ($response['body'] ?? ''), true);

        return is_array($decoded) ? $decoded : [];
    }
}
