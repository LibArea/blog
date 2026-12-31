<?php

declare(strict_types=1);

use App\Models\AccessGrant;
use App\Models\Db;
use App\Models\EntryAuthor;
use App\Models\SectionModerator;
use App\Models\Taxonomy;
use App\Models\User;
use App\Models\UserQuery;
use App\Services\Content\EntryAccess;
use App\Services\Security\ContentPolicy;
use App\Services\Security\Gate;
use App\Services\Security\SectionModerators;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';
require_once __DIR__ . '/Support/SessionMock.php';

/**
 * Юнит-тест доступа к парольной записи через Session-mock.
 *
 * EntryAccess ходит в сессию через фасад App\Models\Session. Подставляя SessionMock,
 * проверяем логику разблокировки БЕЗ Hleb2 и настоящей PHP-сессии.
 */
final class EntryAccessSessionTest extends TestCase
{
    private function access(SessionMock $session): EntryAccess
    {
        $db = new MockDatabase();
        $moderators = new SectionModerators(new SectionModerator($db));
        $gate = new Gate(new UserQuery($db), new User($db), $moderators);
        $policy = new ContentPolicy($gate, new Taxonomy($db), new EntryAuthor($db), $moderators);

        return new EntryAccess($session, new AccessGrant($db), new EntryAuthor($db), $policy);
    }

    private function passwordPost(int $id, string $hash): array
    {
        return ['id' => $id, 'visibility' => 'password', 'password_hash' => $hash, 'type' => 'post', 'author_id' => 0];
    }

    public function testPasswordPostDeniedWhenNotUnlocked(): void
    {
        $access = $this->access(new SessionMock());
        $post = $this->passwordPost(1, password_hash('secret', PASSWORD_DEFAULT));

        $this->assertFalse($access->canView($post, null));
    }

    public function testUnlockAllowsViewing(): void
    {
        $mock = new SessionMock();
        $access = $this->access($mock);

        $hash = password_hash('secret', PASSWORD_DEFAULT);
        $post = $this->passwordPost(1, $hash);

        $access->unlock($post);

        $this->assertTrue($access->canView($post, null));
        $this->assertArrayHasKey('post_unlock_1', $mock->dump());
    }

    public function testLockRemovesUnlock(): void
    {
        $mock = new SessionMock();
        $access = $this->access($mock);

        $post = $this->passwordPost(1, password_hash('secret', PASSWORD_DEFAULT));
        $access->unlock($post);
        $access->lock(1);

        $this->assertFalse($access->canView($post, null));
        $this->assertArrayNotHasKey('post_unlock_1', $mock->dump());
    }

    public function testUnlockKeyIsScopedToPostId(): void
    {
        $mock = new SessionMock();
        $access = $this->access($mock);

        $hash = password_hash('secret', PASSWORD_DEFAULT);
        $postA = $this->passwordPost(5, $hash);
        $postB = $this->passwordPost(6, $hash);

        $access->unlock($postA);

        // Разблокировка поста 5 не открывает пост 6
        $this->assertTrue($access->canView($postA, null));
        $this->assertFalse($access->canView($postB, null));
    }
}
