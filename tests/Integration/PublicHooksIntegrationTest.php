<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestApp.php';
require_once __DIR__ . '/Support/TestClient.php';

/**
 * Хуки публичной темы и фильтр меню на реальном запросе: плагин добавляет
 * разметку в шапку, подвал, карточку записи, шапку списка и пункт меню.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
final class PublicHooksIntegrationTest extends TestCase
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
            self::installHookPlugin(self::$app->dir);
            self::$app->pdo()->exec(
                "INSERT INTO settings (setting_key, setting_value) VALUES ('plugins.enabled', '[\"public-hooks-test\"]')
                 ON DUPLICATE KEY UPDATE setting_value = '[\"public-hooks-test\"]'"
            );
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

        $this->client = self::$app->client();
        $this->client->login();
        self::$app->pdo()->exec(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('auth.totp_required_roles','')
             ON DUPLICATE KEY UPDATE setting_value = ''"
        );
    }

    public function testPublicThemeHooksAndNavFilter(): void
    {
        $postId = $this->createPost();

        $result = $this->client->get('/');
        $this->assertSame(200, $result['status']);
        $body = $result['body'];

        foreach ([
            'header.start',
            'header.actions',
            'header.end',
            'footer.links',
            'post.card.before',
            'post.card.after',
            'listing.header.before',
            'listing.header.after',
        ] as $hook) {
            $this->assertStringContainsString('data-hook="' . $hook . '"', $body, $hook);
        }

        $this->assertStringContainsString('data-hook="post.card.before">' . $postId . '<', $body);
        $this->assertStringContainsString('data-hook="post.card.after">' . $postId . '<', $body);
        $this->assertStringContainsString('data-hook="listing.header.before">home<', $body);
        $this->assertStringContainsString('data-hook="listing.header.after">home<', $body);

        $this->assertStringContainsString('href="/hook-link"', $body);
        $this->assertStringContainsString('>Hook Link</a>', $body);
        $this->assertStringNotContainsString('/skip-me', $body);
    }

    public function testPluginLifecycleHooksFire(): void
    {
        $log = self::$app->dir . '/storage/logs/plugin-events.log';
        @unlink($log);

        $activate = $this->client->request('/admin/plugins/activate', [
            'csrf' => $this->client->csrf($this->client->get('/admin/plugins')['body']),
            'slug' => 'frontend-posts',
        ], false);
        $this->assertSame(302, $activate['status']);
        $events = (string) @file_get_contents($log);
        $this->assertStringContainsString('activated:frontend-posts', $events);

        $deactivate = $this->client->request('/admin/plugins/deactivate', [
            'csrf' => $this->client->csrf($this->client->get('/admin/plugins')['body']),
            'slug' => 'frontend-posts',
        ], false);
        $this->assertSame(302, $deactivate['status']);
        $events = (string) @file_get_contents($log);
        $this->assertStringContainsString('deactivated:frontend-posts', $events);
    }

    private static function installHookPlugin(string $appDir): void
    {
        $dir = $appDir . '/plugins/public-hooks-test';
        mkdir($dir, 0775, true);

        file_put_contents($dir . '/plugin.json', json_encode([
            'manifest' => 1,
            'name' => 'Public hooks test',
            'version' => '1.0.0',
            'requires' => ['api' => '>=1.0 <2.0', 'app' => '>=0.7.5'],
            'class' => 'Plugins\\PublicHooksTest\\Plugin',
            'file' => 'plugin.php',
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        file_put_contents(
            $dir . '/plugin.php',
            <<<'PHP'
<?php

declare(strict_types=1);

namespace Plugins\PublicHooksTest;

use App\Services\Plugins\AbstractPlugin;

final class Plugin extends AbstractPlugin
{
    public function register(): void
    {
        $this->addAction('header.start', static function (): void {
            echo '<div data-hook="header.start">start</div>';
        });
        $this->addAction('header.actions', static function (): void {
            echo '<span data-hook="header.actions">actions</span>';
        });
        $this->addAction('header.end', static function (): void {
            echo '<div data-hook="header.end">end</div>';
        });
        $this->addAction('footer.links', static function (): void {
            echo '<a href="/hook-footer" data-hook="footer.links">footer</a>';
        });
        $this->addAction('entry.card.before', static function (array $post): void {
            echo '<span data-hook="post.card.before">' . (int) ($post['id'] ?? 0) . '</span>';
        });
        $this->addAction('entry.card.after', static function (array $post): void {
            echo '<span data-hook="post.card.after">' . (int) ($post['id'] ?? 0) . '</span>';
        });
        $this->addAction('listing.header.before', static function (array $context): void {
            echo '<div data-hook="listing.header.before">'
                . htmlspecialchars((string) ($context['type'] ?? ''), ENT_QUOTES, 'UTF-8') . '</div>';
        });
        $this->addAction('listing.header.after', static function (array $context): void {
            echo '<div data-hook="listing.header.after">'
                . htmlspecialchars((string) ($context['type'] ?? ''), ENT_QUOTES, 'UTF-8') . '</div>';
        });
        $this->addAction('plugin.activated', static function (string $slug): void {
            file_put_contents(
                dirname(__DIR__, 2) . '/storage/logs/plugin-events.log',
                'activated:' . $slug . "\n",
                FILE_APPEND
            );
        });
        $this->addAction('plugin.deactivated', static function (string $slug): void {
            file_put_contents(
                dirname(__DIR__, 2) . '/storage/logs/plugin-events.log',
                'deactivated:' . $slug . "\n",
                FILE_APPEND
            );
        });

        $this->addFilter('nav.items', static function (array $items): array {
            $items[] = ['label' => 'Hook Link', 'url' => '/hook-link', 'target' => '_blank'];
            $items[] = ['label' => '', 'url' => '/skip-me'];

            return $items;
        });
    }
}
PHP
        );
    }

    private function createPost(): int
    {
        $pdo = self::$app->pdo();
        $data = [
            'type' => 'post',
            'status' => 'published',
            'title' => 'Пост для проверки хуков',
            'slug' => 'hooks-post-' . bin2hex(random_bytes(3)),
            'content_json' => json_encode(['time' => 0, 'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Текст']]]], JSON_UNESCAPED_UNICODE),
            'author_id' => 1,
            'in_sitemap' => 1,
            'published_at' => date('Y-m-d H:i:s', time() - 60),
        ];

        $columns = array_keys($data);
        $placeholders = implode(',', array_fill(0, count($columns), '?'));
        $statement = $pdo->prepare(
            'INSERT INTO entries (`' . implode('`,`', $columns) . '`, created_at, updated_at) VALUES (' . $placeholders . ', NOW(), NOW())'
        );
        $statement->execute(array_values($data));

        return (int) $pdo->lastInsertId();
    }
}
