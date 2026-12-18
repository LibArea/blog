<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestApp.php';
require_once __DIR__ . '/Support/TestClient.php';

/**
 * Рендер темы «Минимал» (nova): главная, пост, категория, архив, поиск.
 *
 * Активирует тему nova на тестовом стенде и проверяет, что публичные
 * страницы отдают 200 и используют фирменные классы. Пропускается,
 * если MySQL недоступен.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
final class NovaThemeTest extends TestCase
{
    private static ?TestApp $app = null;
    private static string $skip = '';

    private TestClient $client;

    public static function setUpBeforeClass(): void
    {
        // Тема может быть не установлена в конкретной сборке — тогда проверять нечего.
        if (!is_dir(dirname(__DIR__, 2) . '/themes/nova')) {
            self::$skip = 'Тема nova не установлена — тест пропущен.';

            return;
        }

        $env = TestApp::databaseEnv();

        if (!TestApp::databaseAvailable($env)) {
            self::$skip = 'MySQL недоступен — тесты темы пропущены.';

            return;
        }

        try {
            self::$app = TestApp::create();
            self::$app->pdo()->exec(
                "INSERT INTO settings (setting_key, setting_value) VALUES ('site.theme','nova')
                 ON DUPLICATE KEY UPDATE setting_value = 'nova'"
            );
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

        // Ссылка «Редактировать» под заголовком показывается по capability post.edit,
        // поэтому проверяем страницу от имени администратора.
        $this->client->login();
    }

    public function testHomeRendersWithNovaBranding(): void
    {
        $result = $this->client->get('/');
        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('class="m-body n-body', $result['body']);
        $this->assertStringContainsString('nova.css', $result['body']);
    }

    public function testPostPageRenders(): void
    {
        $slug = 'nova-post-' . bin2hex(random_bytes(2));
        $this->createPost(['title' => 'Пост для темы', 'slug' => $slug]);

        $result = $this->client->get('/' . $slug);
        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('n-post-title', $result['body']);

        // Администратор (тест логинится) видит ссылку редактирования под заголовком.
        $this->assertStringContainsString('/admin/posts/', $result['body']);
        $this->assertStringContainsString('icon-edit', $result['body']);
    }

    public function testCategoryPageRenders(): void
    {
        // Создаём категорию и привязываем к ней пост, чтобы она попала в список.
        $pdo = self::$app->pdo();
        $pdo->exec("INSERT INTO taxonomies (taxonomy, name, slug) VALUES ('category','Тема nova','nova-cat')");
        $taxId = (int) $pdo->lastInsertId();
        $postId = $this->createPost(['title' => 'Пост в категории', 'slug' => 'nova-cat-post-' . bin2hex(random_bytes(2))]);
        $pdo->prepare('INSERT INTO `term_relationships` (`post_id`,`taxonomy_id`) VALUES (?, ?)')->execute([$postId, $taxId]);

        $result = $this->client->get('/categories');
        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('n-categories', $result['body']);
    }

    public function testSearchRenders(): void
    {
        $result = $this->client->get('/search?q=nova');
        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('n-search', $result['body']);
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
            'INSERT INTO posts (`' . implode('`,`', $columns) . '`, created_at, updated_at) VALUES (' . $placeholders . ', NOW(), NOW())'
        );
        $statement->execute(array_values($data));

        return (int) $pdo->lastInsertId();
    }
}
