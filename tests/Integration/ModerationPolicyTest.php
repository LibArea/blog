<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestApp.php';
require_once __DIR__ . '/Support/TestClient.php';

/**
 * Интеграционные проверки прав и модерации: модераторы разделов,
 * универсальная админка типов и очередь модерации.
 *
 * Как и остальные интеграционные тесты, пропускается без MySQL; в CI
 * выполняется на реальном HTTP-стенде с отдельной базой.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
final class ModerationPolicyTest extends TestCase
{
    private const PASSWORD = 'PolicyPass-2026-qa';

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

        $pdo->exec(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('auth.totp_required_roles','')
             ON DUPLICATE KEY UPDATE setting_value = ''"
        );
        $pdo->prepare(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('roles.custom', ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        )->execute([(string) json_encode([
            'author' => ['name' => 'Автор', 'capabilities' => ['content.create']],
        ], JSON_UNESCAPED_UNICODE)]);

        self::enableReviewType();
    }

    private static function enableReviewType(): void
    {
        $file = self::$app->dir . '/config/post_types.php';
        $types = require $file;
        $types['review'] = [
            'label' => 'Отзывы',
            'public' => true,
            'settings_flag' => null,
            'route' => '/reviews/{slug}',
            'list_route' => null,
            'template' => 'blog/page',
            'list_template' => null,
            'feed' => false,
            'search' => false,
            'sitemap' => false,
            'comments' => false,
            'moderation' => true,
            'capability' => 'content.edit',
            'admin_url' => '/admin/reviews',
            'priority' => 40,
            'fields' => [],
        ];

        file_put_contents(
            $file,
            "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($types, true) . ";\n"
        );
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

    private function client(string $email, string $password = self::PASSWORD): TestClient
    {
        $key = $email . '|' . $password;

        if (isset($this->clients[$key])) {
            return $this->clients[$key];
        }

        $client = self::$app->client();
        $this->assertTrue($client->loginAs($email, $password), 'вход под ' . $email);

        return $this->clients[$key] = $client;
    }

    private function createUser(string $prefix, string $role): int
    {
        $pdo = self::$app->pdo();
        $suffix = bin2hex(random_bytes(3));
        $email = $prefix . '-' . $suffix . '@it-example.test';

        $pdo->prepare(
            'INSERT INTO users (username, email, password, role, is_active, email_verified_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, 1, NOW(), NOW(), NOW())'
        )->execute([$prefix . '-' . $suffix, $email, password_hash(self::PASSWORD, PASSWORD_DEFAULT), $role]);

        return (int) $pdo->lastInsertId();
    }

    private function createCategory(string $name): int
    {
        $pdo = self::$app->pdo();
        $suffix = bin2hex(random_bytes(3));
        $slug = 'cat-' . $suffix;

        $pdo->prepare(
            "INSERT INTO taxonomies (taxonomy, name, slug, created_at) VALUES ('category', ?, ?, NOW())"
        )->execute([$name, $slug]);

        return (int) $pdo->lastInsertId();
    }

    private function createPost(string $title, int $categoryId, int $authorId = 1): int
    {
        $pdo = self::$app->pdo();
        $slug = 'post-' . bin2hex(random_bytes(4));

        $pdo->prepare(
            "INSERT INTO entries (type, status, visibility, title, slug, content_json, author_id, published_at, created_at, updated_at)
             VALUES ('post', 'published', 'public', ?, ?, '{\"time\":0,\"blocks\":[]}', ?, NOW(), NOW(), NOW())"
        )->execute([$title, $slug, $authorId]);
        $id = (int) $pdo->lastInsertId();

        $pdo->prepare('INSERT IGNORE INTO term_relationships (entry_id, taxonomy_id) VALUES (?, ?)')
            ->execute([$id, $categoryId]);

        return $id;
    }

    /** @return array{0:int, 1:string} id записи и её slug */
    private function createPendingViaAuthor(TestClient $author, string $title, ?string $publishedAt = null): array
    {
        $form = $author->get('/admin/type/review/create');
        $this->assertSame(200, $form['status'], 'форма создания типа review');

        $payload = [
            'csrf' => $author->csrf($form['body']),
            'title' => $title,
            'slug' => '',
            'status' => 'published',
            'content_json' => (string) json_encode([
                'time' => 1,
                'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Текст отзыва']]],
            ], JSON_UNESCAPED_UNICODE),
        ];
        if ($publishedAt !== null && $publishedAt !== '') {
            $payload['published_at'] = $publishedAt;
        }
        $result = $author->request('/admin/type/review', $payload, false);

        $this->assertSame(302, $result['status'], 'сохранение записи автором: ' . $result['body']);
        $this->assertMatchesRegularExpression('#/admin/type/review/\d+/edit#', $result['location']);

        $pdo = self::$app->pdo();
        $stmt = $pdo->prepare("SELECT id FROM entries WHERE type = 'review' AND title = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([$title]);
        $id = (int) $stmt->fetchColumn();
        $this->assertGreaterThan(0, $id);

        return [$id, (string) $pdo->query('SELECT slug FROM entries WHERE id = ' . $id)->fetchColumn()];
    }

    /** Администратор назначает модератора в карточке категории; редактор — не может. */
    public function testAdminAssignsSectionModeratorFromCategoryForm(): void
    {
        $pdo = self::$app->pdo();
        $this->assertSame(
            '1',
            (string) $pdo->query(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = 'section_moderators'"
            )->fetchColumn(),
            'таблица section_moderators должна быть создана миграцией'
        );

        $categoryId = $this->createCategory('Раздел для модератора');
        $targetId = $this->createUser('sectionmod', 'user');
        $editorId = $this->createUser('editor', 'editor');
        $targetEmail = (string) $pdo->query('SELECT email FROM users WHERE id = ' . $targetId)->fetchColumn();

        $admin = $this->client(self::$app->email, self::$app->password);
        $edit = $admin->get('/admin/categories/' . $categoryId . '/edit');
        $this->assertSame(200, $edit['status']);
        $this->assertStringContainsString('name="moderators[]"', $edit['body']);
        $this->assertStringContainsString($targetEmail, $edit['body']);

        $save = $admin->request('/admin/categories/' . $categoryId, [
            'csrf' => $admin->csrf($edit['body']),
            'name' => 'Раздел для модератора',
            'slug' => 'cat-' . $categoryId,
            'color' => '',
            'moderators' => [(string) $targetId],
        ], false);
        $this->assertSame(302, $save['status']);

        $count = (int) $pdo->query(
            'SELECT COUNT(*) FROM section_moderators WHERE category_id = ' . $categoryId . ' AND user_id = ' . $targetId
        )->fetchColumn();
        $this->assertSame(1, $count);

        // Редактор (taxonomy.manage, но без user.manage) не видит блок и не может назначить.
        $editorEmail = (string) $pdo->query('SELECT email FROM users WHERE id = ' . $editorId)->fetchColumn();
        $editor = $this->client($editorEmail);
        $editorEdit = $editor->get('/admin/categories/' . $categoryId . '/edit');
        $this->assertSame(200, $editorEdit['status']);
        $this->assertStringNotContainsString('name="moderators[]"', $editorEdit['body']);

        $editorSave = $editor->request('/admin/categories/' . $categoryId, [
            'csrf' => $editor->csrf($editorEdit['body']),
            'name' => 'Раздел для модератора',
            'slug' => 'cat-' . $categoryId,
            'color' => '',
            'moderators' => [(string) $editorId],
        ], false);
        $this->assertSame(302, $editorSave['status']);

        $this->assertSame(1, (int) $pdo->query(
            'SELECT COUNT(*) FROM section_moderators WHERE category_id = ' . $categoryId . ' AND user_id = ' . $targetId
        )->fetchColumn());
        $this->assertSame(0, (int) $pdo->query(
            'SELECT COUNT(*) FROM section_moderators WHERE category_id = ' . $categoryId . ' AND user_id = ' . $editorId
        )->fetchColumn());
    }

    /** Старые назначения из JSON-настройки переносятся в таблицу при применении миграций. */
    public function testLegacySectionModeratorsSettingIsImported(): void
    {
        $pdo = self::$app->pdo();
        $categoryId = $this->createCategory('Раздел из старой настройки');
        $userId = $this->createUser('legacymod', 'user');

        $legacy = [
            (string) $userId => [$categoryId, 99999999],
            'not-a-user' => [$categoryId],
            '99999999' => [$categoryId],
        ];
        $pdo->prepare(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('moderation.section_moderators', ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        )->execute([(string) json_encode($legacy)]);

        $this->runMigrations();

        $this->assertSame(1, (int) $pdo->query(
            'SELECT COUNT(*) FROM section_moderators WHERE user_id = ' . $userId . ' AND category_id = ' . $categoryId
        )->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM section_moderators WHERE category_id = 99999999')
            ->fetchColumn());
        $this->assertFalse($pdo->query(
            "SELECT setting_value FROM settings WHERE setting_key = 'moderation.section_moderators'"
        )->fetchColumn());
    }

    /** Повреждённая настройка модераторов остаётся, а пропуски считаются явно. */
    public function testLegacyModeratorsMalformedSettingIsKept(): void
    {
        $pdo = self::$app->pdo();
        $broken = '{"1": [2, 3';
        $set = $pdo->prepare(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('moderation.section_moderators', ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );
        $set->execute([$broken]);

        $result = (new \App\Services\System\LegacyDataMigrator($pdo))->run();
        $this->assertTrue($result['moderators_kept']);
        $this->assertSame(0, $result['moderators_imported']);
        $this->assertSame($broken, (string) $pdo->query(
            "SELECT setting_value FROM settings WHERE setting_key = 'moderation.section_moderators'"
        )->fetchColumn());

        $categoryId = $this->createCategory('Раздел для переноса');
        $userId = $this->createUser('legacyvalid', 'user');
        $valid = json_encode([
            (string) $userId => [$categoryId, 99999999],
        ]);
        $set->execute([(string) $valid]);

        $result = (new \App\Services\System\LegacyDataMigrator($pdo))->run();
        $this->assertFalse($result['moderators_kept']);
        $this->assertSame(1, $result['moderators_imported']);
        $this->assertSame(1, $result['moderators_skipped']);
        $this->assertSame(1, (int) $pdo->query(
            'SELECT COUNT(*) FROM section_moderators WHERE user_id = ' . $userId . ' AND category_id = ' . $categoryId
        )->fetchColumn());
        $this->assertFalse($pdo->query(
            "SELECT setting_value FROM settings WHERE setting_key = 'moderation.section_moderators'"
        )->fetchColumn());

        // Повторный запуск с тем же исправленным значением не создаёт дублей пар.
        $set->execute([(string) $valid]);
        $again = (new \App\Services\System\LegacyDataMigrator($pdo))->run();
        $this->assertSame(0, $again['moderators_imported']);
        $this->assertSame(1, $again['moderators_skipped']);
        $this->assertSame(1, (int) $pdo->query(
            'SELECT COUNT(*) FROM section_moderators WHERE user_id = ' . $userId . ' AND category_id = ' . $categoryId
        )->fetchColumn());
    }

    /**
     * Повторный запуск миграций песочницы в отдельном процессе: как при обновлении.
     *
     * В самом тесте подключать временный vendor/autoload.php нельзя — его
     * ComposerAutoloaderInit уже загружен из проекта и конфликтует по имени класса.
     */
    private function runMigrations(): void
    {
        $installer = var_export(self::$app->dir . '/app/Services/Installer.php', true);
        $root = var_export(self::$app->dir, true);
        $code = 'require ' . $installer . ';'
            . ' $result = (new \\App\\Services\\Installer(' . $root . '))->migrate();'
            . ' if (!$result["ok"]) { fwrite(STDERR, $result["output"]); exit(1); }';

        $process = proc_open(
            [PHP_BINARY, '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            self::$app->dir
        );
        $this->assertIsResource($process, 'запуск миграций в отдельном процессе');

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $code = proc_close($process);
        $this->assertSame(0, $code, 'миграции: ' . $stdout . $stderr);
    }

    /** Модератор раздела видит свои разделы в админке и не может редактировать чужие. */
    public function testSectionModeratorSeesOnlyOwnSections(): void
    {
        $pdo = self::$app->pdo();
        $categoryA = $this->createCategory('Раздел A');
        $categoryB = $this->createCategory('Раздел B');
        $postA = $this->createPost('Видимая запись раздела A', $categoryA);
        $postB = $this->createPost('Скрытая запись раздела B', $categoryB);

        $moderatorId = $this->createUser('sectionmod', 'user');
        $moderatorEmail = (string) $pdo->query('SELECT email FROM users WHERE id = ' . $moderatorId)->fetchColumn();
        $pdo->prepare('INSERT INTO section_moderators (user_id, category_id) VALUES (?, ?)')
            ->execute([$moderatorId, $categoryA]);

        $client = $this->client($moderatorEmail);

        $list = $client->get('/admin/entries');
        $this->assertSame(200, $list['status']);
        $this->assertStringContainsString('Видимая запись раздела A', $list['body']);
        $this->assertStringNotContainsString('Скрытая запись раздела B', $list['body']);

        $this->assertSame(200, $client->get('/admin/entries/' . $postA . '/edit')['status']);
        $this->assertSame(403, $client->get('/admin/entries/' . $postB . '/edit')['status']);
        $this->assertSame(403, $client->get('/admin/settings')['status']);
    }

    /** Тип с moderation: true отправляет запись в очередь; одобряет модератор, не автор. */
    public function testModerationQueueApproveReject(): void
    {
        $pdo = self::$app->pdo();
        $authorId = $this->createUser('author', 'author');
        $authorEmail = (string) $pdo->query('SELECT email FROM users WHERE id = ' . $authorId)->fetchColumn();
        $author = $this->client($authorEmail);

        [$id1, $slug1] = $this->createPendingViaAuthor($author, 'Отзыв на проверке 1');
        $this->assertSame('pending', (string) $pdo->query('SELECT status FROM entries WHERE id = ' . $id1)->fetchColumn());
        $this->assertSame('review', (string) $pdo->query('SELECT type FROM entries WHERE id = ' . $id1)->fetchColumn());

        $admin = $this->client(self::$app->email, self::$app->password);
        $queue = $admin->get('/admin/type/review?status=pending');
        $this->assertSame(200, $queue['status']);
        $this->assertStringContainsString('Отзыв на проверке 1', $queue['body']);
        $this->assertStringContainsString('/admin/type/review/' . $id1 . '/approve', $queue['body']);
        $this->assertStringContainsString('name="version"', $queue['body']);

        $version1 = (int) $pdo->query('SELECT version FROM entries WHERE id = ' . $id1)->fetchColumn();
        $approve = $admin->request('/admin/type/review/' . $id1 . '/approve', [
            'csrf' => $admin->csrf($queue['body']),
            'version' => (string) $version1,
        ], false);
        $this->assertSame(302, $approve['status']);
        $this->assertSame('published', (string) $pdo->query('SELECT status FROM entries WHERE id = ' . $id1)->fetchColumn());
        $this->assertSame($version1 + 1, (int) $pdo->query('SELECT version FROM entries WHERE id = ' . $id1)->fetchColumn());

        [$id2] = $this->createPendingViaAuthor($author, 'Отзыв на проверке 2');
        $queue2 = $admin->get('/admin/type/review?status=pending');
        $version2 = (int) $pdo->query('SELECT version FROM entries WHERE id = ' . $id2)->fetchColumn();
        $reject = $admin->request('/admin/type/review/' . $id2 . '/reject', [
            'csrf' => $admin->csrf($queue2['body']),
            'version' => (string) $version2,
        ], false);
        $this->assertSame(302, $reject['status']);
        $this->assertSame('draft', (string) $pdo->query('SELECT status FROM entries WHERE id = ' . $id2)->fetchColumn());
        $this->assertSame($version2 + 1, (int) $pdo->query('SELECT version FROM entries WHERE id = ' . $id2)->fetchColumn());

        // Автор с content.create не может одобрить собственную очередь.
        [$id3] = $this->createPendingViaAuthor($author, 'Отзыв на проверке 3');
        $authorQueue = $author->get('/admin/type/review?status=pending');
        $this->assertSame(200, $authorQueue['status']);
        $version3 = (int) $pdo->query('SELECT version FROM entries WHERE id = ' . $id3)->fetchColumn();
        $selfApprove = $author->request('/admin/type/review/' . $id3 . '/approve', [
            'csrf' => $author->csrf($authorQueue['body']),
            'version' => (string) $version3,
        ], false);
        $this->assertSame(403, $selfApprove['status']);
        $this->assertSame('pending', (string) $pdo->query('SELECT status FROM entries WHERE id = ' . $id3)->fetchColumn());

        // Модератор раздела, к которому отнесена запись, одобрить может.
        $categoryId = $this->createCategory('Раздел модерации');
        $pdo->prepare('INSERT IGNORE INTO term_relationships (entry_id, taxonomy_id) VALUES (?, ?)')
            ->execute([$id3, $categoryId]);
        $moderatorId = $this->createUser('reviewmod', 'user');
        $moderatorEmail = (string) $pdo->query('SELECT email FROM users WHERE id = ' . $moderatorId)->fetchColumn();
        $pdo->prepare('INSERT INTO section_moderators (user_id, category_id) VALUES (?, ?)')
            ->execute([$moderatorId, $categoryId]);

        $moderator = $this->client($moderatorEmail);
        $modQueue = $moderator->get('/admin/type/review?status=pending');
        $this->assertSame(200, $modQueue['status']);
        $this->assertStringContainsString('Отзыв на проверке 3', $modQueue['body']);
        $modApprove = $moderator->request('/admin/type/review/' . $id3 . '/approve', [
            'csrf' => $moderator->csrf($modQueue['body']),
            'version' => (string) $version3,
        ], false);
        $this->assertSame(302, $modApprove['status']);
        $this->assertSame('published', (string) $pdo->query('SELECT status FROM entries WHERE id = ' . $id3)->fetchColumn());
        $this->assertSame($version3 + 1, (int) $pdo->query('SELECT version FROM entries WHERE id = ' . $id3)->fetchColumn());

        $this->assertNotSame('', $slug1);
    }

    /** Устаревшее одобрение не публикует уже изменённый черновик. */
    public function testStaleModerationRequestDoesNotChangeRecord(): void
    {
        $pdo = self::$app->pdo();
        $authorId = $this->createUser('staleauthor', 'author');
        $authorEmail = (string) $pdo->query('SELECT email FROM users WHERE id = ' . $authorId)->fetchColumn();
        $author = $this->client($authorEmail);

        [$id] = $this->createPendingViaAuthor($author, 'Отзыв для гонки');
        $version = (int) $pdo->query('SELECT version FROM entries WHERE id = ' . $id)->fetchColumn();

        $admin = $this->client(self::$app->email, self::$app->password);
        $queue = $admin->get('/admin/type/review?status=pending');
        $csrf = $admin->csrf($queue['body']);

        // Вторая сессия сохранила правку: версия выросла, запись стала черновиком.
        $pdo->prepare("UPDATE entries SET title = ?, status = 'draft', version = version + 1 WHERE id = ?")
            ->execute(['Изменённый черновик', $id]);
        $auditSql = "SELECT COUNT(*) FROM audit_logs WHERE action = 'post.approve' AND description LIKE '%#" . $id . "'";
        $beforeAudit = (int) $pdo->query($auditSql)->fetchColumn();

        $stale = $admin->request('/admin/type/review/' . $id . '/approve', [
            'csrf' => $csrf,
            'version' => (string) $version,
        ], false);
        $this->assertSame(302, $stale['status']);

        $row = $pdo->query('SELECT title, status, version FROM entries WHERE id = ' . $id)->fetch();
        $this->assertSame('Изменённый черновик', (string) $row['title']);
        $this->assertSame('draft', (string) $row['status']);
        $this->assertSame($version + 1, (int) $row['version']);
        $afterAudit = (int) $pdo->query($auditSql)->fetchColumn();
        $this->assertSame($beforeAudit, $afterAudit);

        $page = $admin->get('/admin/type/review?status=pending');
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('больше не находится на модерации', $page['body']);

        // Повторное устаревшее отклонение тоже ничего не меняет.
        $reject = $admin->request('/admin/type/review/' . $id . '/reject', [
            'csrf' => $csrf,
            'version' => (string) $version,
        ], false);
        $this->assertSame(302, $reject['status']);
        $row = $pdo->query('SELECT status, version FROM entries WHERE id = ' . $id)->fetch();
        $this->assertSame('draft', (string) $row['status']);
        $this->assertSame($version + 1, (int) $row['version']);

        // Без версии формы действие также отклоняется.
        [$id2] = $this->createPendingViaAuthor($author, 'Отзыв без версии');
        $queue2 = $admin->get('/admin/type/review?status=pending');
        $noVersion = $admin->request('/admin/type/review/' . $id2 . '/approve', [
            'csrf' => $admin->csrf($queue2['body']),
        ], false);
        $this->assertSame(302, $noVersion['status']);
        $this->assertSame('pending', (string) $pdo->query('SELECT status FROM entries WHERE id = ' . $id2)->fetchColumn());
    }

    /** Отложенная дата сохраняется в очереди и используется при одобрении. */
    public function testScheduledDateSurvivesModeration(): void
    {
        $pdo = self::$app->pdo();
        $authorId = $this->createUser('schedauthor', 'author');
        $authorEmail = (string) $pdo->query('SELECT email FROM users WHERE id = ' . $authorId)->fetchColumn();
        $author = $this->client($authorEmail);
        $admin = $this->client(self::$app->email, self::$app->password);

        $futureInput = '2031-12-25T10:30';
        $future = '2031-12-25 10:30:00';
        [$id] = $this->createPendingViaAuthor($author, 'Отзыв с отложенной датой', $futureInput);
        $row = $pdo->query('SELECT status, published_at, version FROM entries WHERE id = ' . $id)->fetch();
        $this->assertSame('pending', (string) $row['status']);
        $this->assertSame($future, (string) $row['published_at']);
        $version = (int) $row['version'];

        $queue = $admin->get('/admin/type/review?status=pending');
        $approve = $admin->request('/admin/type/review/' . $id . '/approve', [
            'csrf' => $admin->csrf($queue['body']),
            'version' => (string) $version,
        ], false);
        $this->assertSame(302, $approve['status']);
        $row = $pdo->query('SELECT status, published_at FROM entries WHERE id = ' . $id)->fetch();
        $this->assertSame('published', (string) $row['status']);
        $this->assertSame($future, (string) $row['published_at']);

        // Пустое поле: при одобрении дата ставится моментом решения.
        [$id2] = $this->createPendingViaAuthor($author, 'Отзыв без даты');
        $row2 = $pdo->query('SELECT status, published_at, version FROM entries WHERE id = ' . $id2)->fetch();
        $this->assertSame('pending', (string) $row2['status']);
        $this->assertNull($row2['published_at']);
        $queue2 = $admin->get('/admin/type/review?status=pending');
        $approve2 = $admin->request('/admin/type/review/' . $id2 . '/approve', [
            'csrf' => $admin->csrf($queue2['body']),
            'version' => (string) $row2['version'],
        ], false);
        $this->assertSame(302, $approve2['status']);
        $publishedAt2 = $pdo->query('SELECT published_at FROM entries WHERE id = ' . $id2)->fetchColumn();
        $this->assertNotFalse($publishedAt2);
        $this->assertNotNull($publishedAt2);

        // Срок уже наступил: запись после одобрения доступна и дата не теряется.
        [$id3] = $this->createPendingViaAuthor($author, 'Отзыв с прошедшей датой', '2020-01-01T09:00');
        $row3 = $pdo->query('SELECT published_at, version FROM entries WHERE id = ' . $id3)->fetch();
        $this->assertSame('2020-01-01 09:00:00', (string) $row3['published_at']);
        $queue3 = $admin->get('/admin/type/review?status=pending');
        $approve3 = $admin->request('/admin/type/review/' . $id3 . '/approve', [
            'csrf' => $admin->csrf($queue3['body']),
            'version' => (string) $row3['version'],
        ], false);
        $this->assertSame(302, $approve3['status']);
        $row3 = $pdo->query('SELECT status, published_at FROM entries WHERE id = ' . $id3)->fetch();
        $this->assertSame('published', (string) $row3['status']);
        $this->assertSame('2020-01-01 09:00:00', (string) $row3['published_at']);
    }
}
