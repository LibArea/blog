<?php

declare(strict_types=1);

use App\Models\Comment;
use App\Models\Db;
use App\Models\Notification;
use App\Services\Comments\CommentPolicy;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

/**
 * Лучший ответ: отметка комментария и права на неё.
 */
final class CommentBestAnswerTest extends TestCase
{
    protected function tearDown(): void
    {
        Db::setAdapter(null);
    }

    public function testSetBestUnsetsPreviousAndMarksApprovedComment(): void
    {
        $db = new MockDatabase([
            'SELECT `id` FROM `comments`' => [['id' => 12]],
        ]);
        Db::setAdapter($db);

        $this->assertTrue((new Comment($db))->setBest(7, 12));

        $sql = implode("\n", array_column($db->queries(), 0));
        $this->assertStringContainsString('SET `is_best` = 0', $sql);
        $this->assertStringContainsString('SET `is_best` = 1', $sql);
        $this->assertStringContainsString('`status` = ?', $sql);
    }

    public function testSetBestRejectsForeignOrPendingComment(): void
    {
        $db = new MockDatabase(['SELECT `id` FROM `comments`' => []]);
        Db::setAdapter($db);

        $this->assertFalse((new Comment($db))->setBest(7, 12));
        $this->assertFalse((new Comment($db))->setBest(0, 12));
    }

    public function testBestForPostsReturnsMarkedIds(): void
    {
        $db = new MockDatabase([
            'SELECT DISTINCT `entry_id` AS `entry_id`' => [['entry_id' => 7], ['entry_id' => 9]],
        ]);
        Db::setAdapter($db);

        $this->assertSame([7 => true, 9 => true], (new Comment($db))->bestForPosts([7, 9, 10]));
        $this->assertSame([], (new Comment($db))->bestForPosts([]));
    }

    public function testBestNotificationIsWired(): void
    {
        $this->assertSame('comment.best', Notification::COMMENT_BEST);

        $notify = (string) file_get_contents(dirname(__DIR__) . '/app/Services/Notifications/Notify.php');
        $this->assertStringContainsString('public function commentBest(array $comment, array $post', $notify);
        $this->assertStringContainsString('Notification::COMMENT_BEST', $notify);
        $this->assertStringContainsString("'comment.best_mail_subject'", $notify);
        $controller = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/Content/CommentController.php');
        $this->assertStringContainsString('->commentBest(', $controller);
    }

    private function policy(?array $viewer): CommentPolicy
    {
        $db = new MockDatabase();

        $moderators = new \App\Services\Security\SectionModerators(new \App\Models\SectionModerator($db));
        $gate = new \App\Services\Security\Gate(new \App\Models\UserQuery($db), new \App\Models\User($db), $moderators);

        return new CommentPolicy($viewer, new \App\Models\User($db), new \App\Models\EntryAuthor($db), $gate);
    }

    public function testPolicyAllowsPostAuthorAndEmailOwner(): void
    {
        $post = ['id' => 0, 'author_id' => 5];
        $this->assertTrue($this->policy(['id' => 5, 'email' => 'a@example.test'])->canMarkBest($post));
        $this->assertFalse($this->policy(null)->canMarkBest($post));
        $this->assertTrue($this->policy(['id' => 9, 'email' => 'Owner@Example.test'])
            ->canMarkBest(['id' => 0, 'author_id' => 5], 'owner@example.test'));
        $this->assertFalse($this->policy(['id' => 9, 'email' => 'other@example.test'])
            ->canMarkBest(['id' => 0, 'author_id' => 5], 'owner@example.test'));
    }
}
