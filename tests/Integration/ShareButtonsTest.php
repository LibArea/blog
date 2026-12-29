<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestApp.php';
require_once __DIR__ . '/Support/TestClient.php';

/**
 * Проверка плагина «Кнопки Поделиться»: активация через plugins.enabled,
 * появление блока под постом, работа статики плагина.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
final class ShareButtonsTest extends TestCase
{
    private static ?TestApp $app = null;
    private static string $skip = '';

    private TestClient $client;

    public static function setUpBeforeClass(): void
    {
        $env = TestApp::databaseEnv();

        if (!TestApp::databaseAvailable($env)) {
            self::$skip = 'MySQL недоступен — тесты плагина пропущены.';

            return;
        }

        try {
            self::$app = TestApp::create();
            // Включить плагин share-buttons на тестовом стенде.
            self::$app->pdo()->exec(
                "INSERT INTO settings (setting_key, setting_value) VALUES ('plugins.enabled', '[\"share-buttons\"]')
                 ON DUPLICATE KEY UPDATE setting_value = '[\"share-buttons\"]'"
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
        // Логинимся, чтобы на запросах была cookie: PageCache не кеширует
        // страницы с сессией, иначе тест плагина был бы недетерминирован.
        $this->client->login();
    }

    public function testShareButtonsRenderOnPost()
    {
        $postId = $this->createPost(['title' => 'Пост для шаринга', 'slug' => 'share-post-' . bin2hex(random_bytes(2))]);

        $pdo = self::$app->pdo();
        $row = $pdo->query('SELECT `slug` FROM `entries` WHERE `id` = ' . (int) $postId)->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $slug = (string) $row['slug'];

        $result = $this->client->get('/' . $slug);
        $this->assertSame(200, $result['status']);

        // Блок «Поделиться» с кнопками сетей и копирования.
        $this->assertStringContainsString('data-sb-url=', $result['body']);
        $this->assertStringContainsString('data-sb-copy', $result['body']);
        $this->assertStringContainsString('t.me/share/url', $result['body']);
        $this->assertStringContainsString('connect.ok.ru/offer', $result['body']);
        $this->assertStringContainsString('/plugin/share-buttons/assets/share-buttons.css', $result['body']);
        $this->assertStringContainsString('/plugin/share-buttons/assets/share.js', $result['body']);
    }

    public function testShareButtonsHiddenOnNonPostPage(): void
    {
        // На странице без поста (главная) сам блок не выводится.
        // CSS плагина подключается в head всегда — проверяем именно
        // появление HTML-блока кнопок (data-sb-url), а не стилей.
        $result = $this->client->get('/');
        $this->assertSame(200, $result['status']);
        $this->assertStringNotContainsString('data-sb-url=', $result['body']);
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
