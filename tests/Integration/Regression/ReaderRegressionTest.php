<?php

declare(strict_types=1);

require_once __DIR__ . '/ReviewTestCase.php';

/**
 * Регрессионные проверки подписчика/ленты на песочнице.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
final class ReaderRegressionTest extends ReviewTestCase
{
    private TestClient $admin;
    private int $postId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setting('auth.totp_required_roles', '');
        $this->setting('mail.transport', 'log');
        $this->setting('mail.notify_comments', '0');
        $this->setting('reactions.posts_mode', 'likes');
        $this->setting('reactions.guests', '1');
        $this->admin = $this->app->client();
        $this->admin->login();
        $this->db->exec(
            "INSERT INTO entries (author_id, slug, title, type, status, published_at, updated_at)
             VALUES (1, 'reader-test', 'Example', 'post', 'published', '2025-01-01', '2025-01-02')"
        );
        $this->postId = (int) $this->db->lastInsertId();
    }

    public function testPendingReplyIsNotMailedToReader(): void
    {
        $this->setting('antispam.mode', 'soft');
        $this->setting('antispam.stopwords', 'reviewword');
        $parent = $this->comment();
        $this->admin->request('/comment', [
            'csrf' => $this->admin->csrfCookie(),
            'slug' => 'reader-test',
            'parent_id' => (string) $parent,
            'content' => 'A pending reply with reviewword',
        ], false);
        self::assertSame('pending', $this->db->query(
            "SELECT status FROM comments WHERE parent_id = $parent"
        )->fetchColumn());
        $path = $this->app->dir . '/storage/logs/mail.log';
        $mail = is_file($path) ? (string) file_get_contents($path) : '';
        self::assertStringNotContainsString('To: reader@example.org', $mail);
    }

    public function testHabraRendersFlatCommentList(): void
    {
        $this->setting('site.theme', 'habra');
        $this->setting('comments.mode', 'flat');
        $this->comment();
        $response = $this->admin->get('/reader-test');
        self::assertSame(200, $response['status']);
        self::assertStringContainsString('Example comment', $response['body']);
    }

    public function testFollowButtonMatchesSubscriptionAfterParentIsRemoved(): void
    {
        $parent = $this->comment();
        $this->db->exec(
            "INSERT INTO comments (entry_id, parent_id, author_name, content, status)
             VALUES ($this->postId, $parent, 'Reader', 'Visible reply', 'approved')"
        );
        $child = (int) $this->db->lastInsertId();
        $this->db->exec("UPDATE comments SET deleted_at = NOW() WHERE id = $parent");
        $this->admin->request("/comment/$child/subscribe", ['csrf' => $this->admin->csrfCookie()], false);
        $html = $this->admin->get('/reader-test')['body'];
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn());
        self::assertSame(1, preg_match('~action="/comment/' . $child . '/subscribe".*?aria-pressed="([^"]*)"~s', $html, $m));
        self::assertSame('true', $m[1]);
    }

    public function testUndoReturnsOriginalWeight(): void
    {
        $this->enableKarma();
        $this->setting('plugin.karma.weight', '1');
        $guest = $this->app->client();
        $guest->get('/reader-test');
        $this->toggle($guest, true);
        $score = fn () => (int) $this->db->query('SELECT score FROM user_karma WHERE user_id = 1')->fetchColumn();
        self::assertSame(1, $score());
        $this->setting('plugin.karma.weight', '5');
        $this->toggle($guest, false);
        self::assertSame(0, $score());
    }

    public function testGuestReactionStateIsNotShared(): void
    {
        $this->enableKarma();
        $guest = $this->app->client();
        $guest->get('/reader-test');
        $this->toggle($guest, true);
        // Тот же посетитель без сессии, с тем же User-Agent, открывает статью первым.
        $this->app->client()->get('/reader-test');
        $load = function (string $suffix): bool {
            $context = stream_context_create(['http' => ['user_agent' => 'Safari/605.1.15', 'timeout' => 5]]);
            $page = file_get_contents($this->app->url('/reader-test' . $suffix), false, $context);
            self::assertIsString($page);
            self::assertStringContainsString('data-reaction-type="post"', $page);
            return str_contains($page, 'm-reaction is-active');
        };
        $fromCache = $load('');
        self::assertFalse($load('?utm_source=control'));
        self::assertFalse($fromCache);
    }

    public function testViewIsNotAnEditorialChange(): void
    {
        $read = fn () => $this->db->query(
            "SELECT views, updated_at FROM entries WHERE id = $this->postId"
        )->fetch(PDO::FETCH_ASSOC);
        $before = $read();
        self::assertSame(200, $this->app->client()->get('/reader-test')['status']);
        $after = $read();
        self::assertSame((int) $before['views'] + 1, (int) $after['views']);
        self::assertSame($before['updated_at'], $after['updated_at']);
    }

    public function testRepeatedApprovalSendsOnlyOneNotification(): void
    {
        $id = $this->comment();
        $this->db->exec("UPDATE comments SET status = 'pending' WHERE id = $id");
        $count = fn () => (int) $this->db->query(
            "SELECT COUNT(*) FROM notifications WHERE target_type = 'comment' AND target_id = $id
             AND type = 'comment.approved'"
        )->fetchColumn();
        for ($i = 0; $i < 2; $i++) {
            $r = $this->admin->request('/admin/comments/status', [
                'csrf' => $this->admin->csrfCookie(), 'id' => (string) $id, 'status' => 'approved',
            ], false);
            self::assertSame(302, $r['status']);
            self::assertSame(1, $count(), 'Каждое повторное одобрение должно оставлять один экземпляр уведомления.');
        }
    }

    private function setting(string $key, string $value): void
    {
        $this->db->prepare(
            'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        )->execute([$key, $value]);
    }

    private function comment(): int
    {
        $this->db->exec(
            "INSERT INTO users (username, email, is_active, email_verified_at, notify_replies)
             VALUES ('reader', 'reader@example.org', 1, NOW(), 1)"
        );
        $user = (int) $this->db->lastInsertId();
        $this->db->exec(
            "INSERT INTO comments (entry_id, user_id, content, status)
             VALUES ($this->postId, $user, 'Example comment', 'approved')"
        );
        return (int) $this->db->lastInsertId();
    }

    private function enableKarma(): void
    {
        $this->admin->get('/admin/plugins');
        foreach (['deactivate', 'activate'] as $action) {
            $this->admin->request('/admin/plugins/' . $action, [
                'csrf' => $this->admin->csrfCookie(), 'slug' => 'karma',
            ], false);
        }
        self::assertSame(200, $this->app->client()->get('/?sort=karma')['status']);
    }

    private function toggle(TestClient $guest, bool $expected): void
    {
        $response = $guest->post('/reactions/toggle', [
            'csrf' => $guest->csrfCookie(), 'type' => 'post',
            'target_id' => (string) $this->postId, 'kind' => 'like',
        ]);
        self::assertSame(200, $response['status']);
        self::assertSame($expected, json_decode($response['body'], true)['active'] ?? null);
    }
}
