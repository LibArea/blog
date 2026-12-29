<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestApp.php';
require_once __DIR__ . '/Support/TestClient.php';

/**
 * Интеграционная проверка права media.upload: автор загружает изображения,
 * видит в пикере только свои файлы, но не имеет доступа к полной медиатеке.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
final class MediaUploadCapabilityTest extends TestCase
{
    private const PASSWORD = 'MediaPass-2026-qa';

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

        $pdo->exec(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('auth.totp_required_roles','')
             ON DUPLICATE KEY UPDATE setting_value = ''"
        );

        $rawRoles = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'roles.custom'")->fetchColumn();
        $roles = json_decode((string) ($rawRoles ?: ''), true);
        $roles = is_array($roles) ? $roles : [];
        $roles['author'] = [
            'name' => 'Автор',
            'capabilities' => ['content.create', 'media.upload'],
        ];

        $pdo->prepare(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('roles.custom', ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        )->execute([(string) json_encode($roles, JSON_UNESCAPED_UNICODE)]);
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

    public function testAuthorWithUploadOnlySeesAndUsesOwnMedia(): void
    {
        $pdo = self::$app->pdo();
        $suffix = bin2hex(random_bytes(4));

        $adminId = (int) $pdo->query(
            'SELECT id FROM users WHERE email = ' . $pdo->quote(self::$app->email)
        )->fetchColumn();
        $this->assertGreaterThan(0, $adminId);

        $email = 'media-author-' . $suffix . '@it-example.test';
        $pdo->prepare(
            "INSERT INTO users (username, email, password, role, is_active, email_verified_at, created_at, updated_at)
             VALUES (?, ?, ?, 'author', 1, NOW(), NOW(), NOW())"
        )->execute(['mediaauthor-' . $suffix, $email, password_hash(self::PASSWORD, PASSWORD_DEFAULT)]);
        $authorId = (int) $pdo->lastInsertId();

        $ownId = $this->createMedia($authorId, 'own-' . $suffix);
        $foreignId = $this->createMedia($adminId, 'foreign-' . $suffix);

        $client = self::$app->client();
        $this->assertTrue($client->loginAs($email, self::PASSWORD), 'вход автора с media.upload');

        // Полная медиатека автору недоступна.
        $this->assertSame(403, $client->get('/admin/media')['status']);

        // Пикер отдаёт только собственные файлы.
        $picker = $client->get('/admin/media/picker?tab=all');
        $this->assertSame(200, $picker['status'], $picker['body']);
        $json = json_decode((string) $picker['body'], true);
        $this->assertIsArray($json, $picker['body']);
        $ids = array_map(static fn (array $item): int => (int) ($item['id'] ?? 0), (array) ($json['items'] ?? []));
        $this->assertContains($ownId, $ids);
        $this->assertNotContains($foreignId, $ids);
        $this->assertStringContainsString('own-' . $suffix, (string) $picker['body']);
        $this->assertStringNotContainsString('foreign-' . $suffix, (string) $picker['body']);

        // Загрузка через админский endpoint доступна с media.upload.
        $csrf = (string) ($json['csrf'] ?? '');
        $this->assertNotSame('', $csrf);
        $upload = $client->postMultipart('/admin/media/upload', ['csrf' => $csrf], [
            'file' => ['name' => 'upload-' . $suffix . '.png', 'content' => $this->makePng(), 'type' => 'image/png'],
        ]);
        $uploadJson = json_decode((string) $upload['body'], true);
        $this->assertIsArray($uploadJson, $upload['body']);
        $this->assertSame(1, $uploadJson['success'] ?? 0, $upload['body']);
        $uploadedId = (int) ($uploadJson['file']['id'] ?? 0);
        $this->assertGreaterThan(0, $uploadedId);
        $this->assertSame(
            $authorId,
            (int) $pdo->query('SELECT user_id FROM media WHERE id = ' . $uploadedId)->fetchColumn()
        );

        // В форме записи видны загрузка и выбор обложки из ограниченного каталога.
        $form = $client->get('/admin/entries/create');
        $this->assertSame(200, $form['status'], $form['body']);
        $this->assertStringContainsString('id="cover-choose"', (string) $form['body']);
        $this->assertStringContainsString('id="editor-insert-media"', (string) $form['body']);

        // Чужая обложка отклоняется при сохранении записи.
        $foreignEntryId = $this->createEntry($client, 'foreign-cover-' . $suffix, $foreignId);
        $foreignCover = $pdo->query('SELECT cover_id FROM entries WHERE id = ' . $foreignEntryId)->fetchColumn();
        $this->assertTrue($foreignCover === null || (int) $foreignCover === 0, 'чужая обложка не должна сохраняться');

        // Свой файл в качестве обложки сохраняется.
        $ownEntryId = $this->createEntry($client, 'own-cover-' . $suffix, $uploadedId);
        $ownCover = (int) $pdo->query('SELECT cover_id FROM entries WHERE id = ' . $ownEntryId)->fetchColumn();
        $this->assertSame($uploadedId, $ownCover);
    }

    private function createMedia(int $userId, string $tag): int
    {
        $pdo = self::$app->pdo();
        $path = 'uploads/' . $tag . '.png';

        $pdo->prepare(
            'INSERT INTO media (disk, path, mime, width, height, bytes, alt, created_at, user_id, purpose)
             VALUES (?, ?, ?, 40, 40, 100, ?, NOW(), ?, ?)'
        )->execute(['local', $path, 'image/png', $tag, $userId, 'post']);

        return (int) $pdo->lastInsertId();
    }

    private function createEntry(TestClient $client, string $slug, int $coverId): int
    {
        $form = $client->get('/admin/entries/create');
        $this->assertSame(200, $form['status'], $form['body']);

        $result = $client->request('/admin/entries', [
            'csrf' => $client->csrf((string) $form['body']),
            'title' => 'Запись ' . $slug,
            'slug' => $slug,
            'status' => 'draft',
            'content_json' => (string) json_encode([
                'time' => 1,
                'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Текст записи']]],
            ], JSON_UNESCAPED_UNICODE),
            'cover_id' => (string) $coverId,
        ], false);

        $this->assertSame(302, $result['status'], 'сохранение записи: ' . $result['body']);

        $stmt = self::$app->pdo()->prepare('SELECT id FROM entries WHERE slug = ?');
        $stmt->execute([$slug]);
        $id = (int) $stmt->fetchColumn();
        $this->assertGreaterThan(0, $id);

        return $id;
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
