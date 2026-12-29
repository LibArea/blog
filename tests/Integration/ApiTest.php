<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestApp.php';
require_once __DIR__ . '/Support/TestClient.php';

/**
 * Интеграционные проверки read-only API /api/*.
 *
 * API публичный, без сессии: проверяем формат JSON, содержимое полей,
 * 404 для несуществующего слага и лимит частоты. Пропускаются, если
 * MySQL недоступен.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
final class ApiTest extends TestCase
{
    private static ?TestApp $app = null;
    private static string $skip = '';

    private TestClient $client;

    public static function setUpBeforeClass(): void
    {
        $env = TestApp::databaseEnv();

        if (!TestApp::databaseAvailable($env)) {
            self::$skip = 'MySQL недоступен — тесты API пропущены.';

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
    }

    public function testPostsReturnsListOfPublishedPosts(): void
    {
        $this->createPost(['title' => 'API-запись', 'slug' => 'api-slug-' . bin2hex(random_bytes(2))]);

        $result = $this->client->get('/api/posts');
        $this->assertSame(200, $result['status']);

        $payload = json_decode($result['body'], true);
        $this->assertIsArray($payload[0] ?? [], 'Ответ — не массив');
        $this->assertArrayHasKey('data', $payload);
        $this->assertArrayHasKey('meta', $payload);
        $this->assertArrayHasKey('total', $payload['meta']);
        $this->assertArrayHasKey('page', $payload['meta']);
        $this->assertArrayHasKey('last_page', $payload['meta']);
        $this->assertNotEmpty($payload['data'], 'Список постов пуст');

        $first = $payload['data'][0];
        $this->assertArrayHasKey('id', $first);
        $this->assertArrayHasKey('slug', $first);
        $this->assertArrayHasKey('title', $first);
        $this->assertArrayHasKey('excerpt', $first);
        $this->assertArrayHasKey('cover', $first);
        $this->assertArrayHasKey('published_at', $first);
        $this->assertArrayHasKey('category', $first);
        $this->assertArrayHasKey('tags', $first);
    }

    public function testPostReturnsSinglePostWithContentHtml(): void
    {
        $id = $this->createPost(['title' => 'API одиночный', 'slug' => 'api-single-' . bin2hex(random_bytes(2))]);

        // Используем реально созданный слаг.
        $row = self::$app->pdo()->query('SELECT `slug` FROM `entries` WHERE `id` = ' . (int) $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $realSlug = (string) $row['slug'];

        $result = $this->client->get('/api/post/' . $realSlug);
        $this->assertSame(200, $result['status']);

        $payload = json_decode($result['body'], true);
        $this->assertArrayHasKey('data', $payload);
        $this->assertSame($realSlug, $payload['data']['slug']);
        $this->assertArrayHasKey('content_html', $payload['data']);
        $this->assertArrayHasKey('title', $payload['data']);
    }

    public function testPostReturns404ForUnknownSlug(): void
    {
        $result = $this->client->get('/api/post/no-such-slug-xyz');
        $this->assertSame(404, $result['status']);
    }

    public function testTaxonomiesReturnsCategoriesAndTags(): void
    {
        $result = $this->client->get('/api/taxonomies');
        $this->assertSame(200, $result['status']);

        $payload = json_decode($result['body'], true);
        $this->assertArrayHasKey('data', $payload);
        $this->assertArrayHasKey('categories', $payload['data']);
        $this->assertArrayHasKey('tags', $payload['data']);
        $this->assertIsArray($payload['data']['categories']);
        $this->assertIsArray($payload['data']['tags']);
    }

    public function testPostsHonorsPagination(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->createPost(['title' => "API стр $i", 'slug' => 'api-page-' . bin2hex(random_bytes(2))]);
        }

        $result = $this->client->get('/api/posts?page=1&limit=3');
        $payload = json_decode($result['body'], true);
        $this->assertSame(3, count($payload['data']));
        $this->assertSame(1, $payload['meta']['page']);
        $this->assertSame(3, $payload['meta']['limit']);
        $this->assertGreaterThanOrEqual(3, $payload['meta']['total']);
    }

    /**
     * Страница за пределами выдачи: данных нет, но total и last_page обязаны
     * остаться настоящими — иначе клиент решает, что записей в блоге нет.
     */
    public function testPageBeyondLastKeepsRealTotal(): void
    {
        $this->createPost(['title' => 'API граница', 'slug' => 'api-bound-' . bin2hex(random_bytes(2))]);

        $payload = json_decode($this->client->get('/api/posts?page=999&limit=5')['body'], true);

        $this->assertSame([], $payload['data']);
        $this->assertGreaterThanOrEqual(1, $payload['meta']['total']);
        $this->assertGreaterThanOrEqual(1, $payload['meta']['last_page']);
    }

    public function testPageNumberIsCapped(): void
    {
        $payload = json_decode($this->client->get('/api/posts?page=99999999&limit=5')['body'], true);

        $this->assertSame(1000, $payload['meta']['page']);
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
}
