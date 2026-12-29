<?php

declare(strict_types=1);

require_once __DIR__ . '/ReviewTestCase.php';

/**
 * Регрессионные проверки контента (публикация, списки, поиск) на песочнице.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
final class ContentRegressionTest extends ReviewTestCase
{
    private TestClient $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('auth.totp_required_roles', '')
             ON DUPLICATE KEY UPDATE setting_value = ''"
        );
        // Эти проверки идут через /publish, поэтому плагин публикации включаем явно.
        $this->db->exec(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('plugins.enabled', '[\"frontend-posts\"]')
             ON DUPLICATE KEY UPDATE setting_value = '[\"frontend-posts\"]'"
        );
        $this->admin = $this->app->client();
        $this->admin->login();
    }

    public function testRetryAfterValidationErrorCannotOverwriteAnotherEditorsChanges(): void
    {
        $id = $this->publish();
        $path = '/publish/edit/' . $id;
        $oldForm = $this->admin->get($path)['body'];
        $oldVersion = $this->version($oldForm);

        $email = 'writer@example.com';
        $this->db->prepare(
            "INSERT INTO users (username, email, password, role, is_active, email_verified_at)
             VALUES ('writer', ?, ?, 'editor', 1, NOW())"
        )->execute([$email, password_hash($this->app->password, PASSWORD_DEFAULT)]);
        $editor = $this->app->client();
        self::assertTrue($editor->loginAs($email, $this->app->password));
        $this->edit($id, ['content_json' => $this->content('Second version')], $editor);
        $saved = $this->db->query("SELECT content_json FROM entries WHERE id = $id")->fetchColumn();
        self::assertStringContainsString('Second version', $saved);

        // Первая вкладка отправляет исходную версию без обязательного заголовка.
        $invalid = $this->admin->post($path, [
            'csrf' => $this->admin->csrf($oldForm),
            'version' => $oldVersion,
            'title' => '',
        ] + $this->fields());
        self::assertSame(200, $invalid['status']);
        self::assertStringContainsString('Введите заголовок', $invalid['body']);

        // При повторной отправке браузер берёт версию из ответа с ошибкой.
        $retry = $this->admin->post($path, [
            'csrf' => $this->admin->csrf($invalid['body']),
            'version' => $this->version($invalid['body']),
            'title' => 'Corrected title',
        ] + $this->fields());
        self::assertContains($retry['status'], [200, 409]);
        self::assertSame(
            $saved,
            $this->db->query("SELECT content_json FROM entries WHERE id = $id")->fetchColumn(),
            'Исправление заголовка затёрло текст другого редактора.'
        );
    }

    public function testFrontEndEditPreservesSeriesMetadata(): void
    {
        $id = $this->publish();
        $series = ['series_order' => '1', 'series_slug' => '"books"', 'series_title' => '"Books"'];
        $insert = $this->db->prepare('INSERT INTO entry_meta (entry_id, meta_key, meta_value) VALUES (?, ?, ?)');
        foreach ($series as $key => $value) {
            $insert->execute([$id, $key, $value]);
        }

        $this->edit($id, ['title' => 'Updated']);
        $rows = $this->db->query(
            "SELECT meta_key, meta_value FROM entry_meta WHERE entry_id = $id
             AND meta_key IN ('series_slug', 'series_title', 'series_order') ORDER BY meta_key"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertSame($series, $rows, 'В форме нет полей серии, поэтому их значения должны сохраниться.');
    }

    public function testTagsDifferingOnlyInCaseDoNotPreventPublication(): void
    {
        $id = $this->publish(['tags' => 'PHP, php']);
        $count = $this->db->query(
            "SELECT COUNT(*) FROM term_relationships tr JOIN taxonomies t ON t.id = tr.taxonomy_id
             WHERE tr.entry_id = $id AND t.taxonomy = 'tag' AND t.slug = 'php'"
        )->fetchColumn();
        self::assertSame(1, (int) $count, 'У записи должна быть одна связь с тегом php.');
    }

    public function testPublicTitleIsEscapedExactlyOnce(): void
    {
        $title = 'Book "A & B"';
        $id = $this->publish(['title' => $title]);
        $html = $this->publicPage($id);
        self::assertSame(1, preg_match('~<h1 class="m-title">(.*?)</h1>~s', $html, $match));
        self::assertSame($title, html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function testContactSlugProducesReachableArticle(): void
    {
        $id = $this->publish(['slug' => 'contact']);
        self::assertTrue(
            str_contains($this->publicPage($id), '<h1 class="m-title">Review article</h1>'),
            'Сохранённая ссылка должна вести к статье, даже если исходный адрес занят формой контактов.'
        );
    }

    public function testLatestRevisionIncludesChangesToExcerptAndSeoOnly(): void
    {
        $id = $this->publish();
        $changes = ['excerpt' => 'New excerpt', 'seo_title' => 'New search title'];
        $this->edit($id, $changes);
        self::assertSame($changes, $this->db->query("SELECT excerpt, seo_title FROM entries WHERE id = $id")->fetch());
        $revision = $this->db->query(
            "SELECT excerpt, seo_title FROM entry_revisions WHERE entry_id = $id ORDER BY id DESC LIMIT 1"
        )->fetch();
        self::assertSame($changes, $revision, 'Последняя ревизия должна содержать обновлённый анонс и SEO.');
    }

    public function testAuthorCanReclaimPreviousSlug(): void
    {
        $id = $this->publish();
        $this->edit($id, ['slug' => 'another-address']);
        $this->edit($id, ['slug' => 'review-article']);
        self::assertSame('review-article', $this->db->query("SELECT slug FROM entries WHERE id = $id")->fetchColumn());
    }

    public function testEditorCanRecoverAutosavedTitleAndExcerpt(): void
    {
        $id = $this->publish();
        $r = $this->admin->post("/admin/entries/$id/autosave", [
            'csrf' => $this->admin->csrfCookie(),
            'title' => 'MyDraftHeading',
            'excerpt' => 'MyDraftLead',
            'content_json' => $this->content('MyDraftBody'),
        ]);
        self::assertSame(1, json_decode($r['body'], true)['ok'] ?? null);
        $html = $this->admin->get("/admin/entries/$id/edit")['body'];
        self::assertStringContainsString('MyDraftBody', $html);
        self::assertTrue(
            str_contains($html, 'MyDraftHeading') && str_contains($html, 'MyDraftLead'),
            'Форма восстановления не получила заголовок и анонс из автосохранения.'
        );
    }

    public function testScheduledArticleHasNoImmediatelyDispatchableWebmentions(): void
    {
        // Проверяем только очередь. Не запускаем отправку и планировщик.
        touch($this->app->dir . '/storage/cache/maintenance.at');
        $this->db->exec(
            "INSERT INTO settings (setting_key, setting_value)
             VALUES ('webmention.enabled', '1'), ('webmention.outgoing', '1')
             ON DUPLICATE KEY UPDATE setting_value = '1'"
        );
        $id = $this->publish([
            'published_at' => date('Y-m-d\\TH:i', time() + 604800),
            'content_json' => $this->content('Read <a href="https://example.invalid/article">this</a>.'),
        ]);
        self::assertSame(1, (int) $this->db->query(
            "SELECT published_at > NOW() FROM entries WHERE id = $id"
        )->fetchColumn());
        self::assertSame(404, $this->app->client()->get('/review-article')['status']);
        // Условия готовности соответствуют Webmention::outgoingPending() в версии 0.7.7.
        $ready = $this->db->query(
            "SELECT COUNT(*) FROM webmentions_outbox WHERE source LIKE '%/review-article'
             AND status = 'pending' AND attempts < 5
             AND (locked_at IS NULL OR locked_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE))"
        )->fetchColumn();
        self::assertSame(0, (int) $ready, 'Отложенная статья уже попала в очередь готовых к отправке.');
    }

    private function publish(array $overrides = []): int
    {
        $form = $this->admin->get('/publish')['body'];
        self::assertStringContainsString('id="post-form"', $form);
        $data = ['csrf' => $this->admin->csrf($form)] + $overrides + $this->fields();
        $response = $this->admin->request('/publish', $data, false);
        self::assertSame(302, $response['status'], 'Публикация не завершилась. Теги «' . $data['tags'] . '».');

        $location = (string) $response['location'];
        $status = (string) ($data['status'] ?? 'draft');
        $publishedAt = trim((string) ($data['published_at'] ?? ''));

        if ($status === 'published' && $publishedAt === '') {
            $path = (string) parse_url($location, PHP_URL_PATH);
            self::assertNotSame('', $path, 'После публикации редирект должен вести на статью.');
            $slug = basename($path);
            $statement = $this->db->prepare('SELECT id FROM entries WHERE slug = ? ORDER BY id DESC LIMIT 1');
            $statement->execute([$slug]);
            $id = (int) $statement->fetchColumn();
            self::assertGreaterThan(0, $id, 'Опубликованная запись не найдена по адресу редиректа.');
            return $id;
        }

        self::assertSame(1, preg_match('#/publish/edit/(\d+)\?saved=1#', $location, $match));
        return (int) $match[1];
    }

    private function edit(int $id, array $changes, ?TestClient $client = null): void
    {
        $client ??= $this->admin;
        $path = '/publish/edit/' . $id;
        $form = $client->get($path)['body'];
        $data = ['csrf' => $client->csrf($form), 'version' => $this->version($form)] + $changes + $this->fields();
        $response = $client->request($path, $data, false);
        self::assertSame(302, $response['status']);
        self::assertStringContainsString('saved=1', $response['location']);
    }

    private function version(string $html): string
    {
        self::assertSame(1, preg_match('/name="version" value="(\d+)"/', $html, $match));
        return $match[1];
    }

    private function publicPage(int $id): string
    {
        $slug = $this->db->query("SELECT slug FROM entries WHERE id = $id")->fetchColumn();
        self::assertNotEmpty($slug);
        $page = $this->app->client()->get('/' . $slug);
        self::assertSame(200, $page['status']);
        return $page['body'];
    }

    private function fields(): array
    {
        return [
            'title' => 'Review article',
            'slug' => 'review-article',
            'status' => 'published',
            'tags' => '',
            'content_json' => $this->content('First version'),
        ];
    }

    private function content(string $text): string
    {
        // Фиксируем время, чтобы изменение только метаданных не меняло JSON редактора.
        return json_encode([
            'time' => 1000,
            'blocks' => [['type' => 'paragraph', 'data' => ['text' => $text]]],
        ], JSON_THROW_ON_ERROR);
    }
}
