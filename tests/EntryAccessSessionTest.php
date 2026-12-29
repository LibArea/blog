<?php

declare(strict_types=1);

use App\Services\Content\EntryAccess;
use App\Models\Session;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/SessionMock.php';

/**
 * Юнит-тест доступа к парольной записи через Session-mock.
 *
 * EntryAccess ходит в сессию через фасад App\Models\Session. Подставляя SessionMock,
 * проверяем логику разблокировки БЕЗ Hleb2 и настоящей PHP-сессии.
 */
final class EntryAccessSessionTest extends TestCase
{
    protected function tearDown(): void
    {
        Session::setAdapter(null);
    }

    private function passwordPost(int $id, string $hash): array
    {
        return ['id' => $id, 'visibility' => 'password', 'password_hash' => $hash, 'type' => 'post', 'author_id' => 0];
    }

    public function testPasswordPostDeniedWhenNotUnlocked(): void
    {
        Session::setAdapter(new SessionMock());
        $post = $this->passwordPost(1, password_hash('secret', PASSWORD_DEFAULT));

        $this->assertFalse(EntryAccess::canView($post, null));
    }

    public function testUnlockAllowsViewing(): void
    {
        $mock = new SessionMock();
        Session::setAdapter($mock);

        $hash = password_hash('secret', PASSWORD_DEFAULT);
        $post = $this->passwordPost(1, $hash);

        EntryAccess::unlock($post);

        $this->assertTrue(EntryAccess::canView($post, null));
        $this->assertArrayHasKey('post_unlock_1', $mock->dump());
    }

    public function testLockRemovesUnlock(): void
    {
        $mock = new SessionMock();
        Session::setAdapter($mock);

        $post = $this->passwordPost(1, password_hash('secret', PASSWORD_DEFAULT));
        EntryAccess::unlock($post);
        EntryAccess::lock(1);

        $this->assertFalse(EntryAccess::canView($post, null));
        $this->assertArrayNotHasKey('post_unlock_1', $mock->dump());
    }

    public function testUnlockKeyIsScopedToPostId(): void
    {
        $mock = new SessionMock();
        Session::setAdapter($mock);

        $hash = password_hash('secret', PASSWORD_DEFAULT);
        $postA = $this->passwordPost(5, $hash);
        $postB = $this->passwordPost(6, $hash);

        EntryAccess::unlock($postA);

        // Разблокировка поста 5 не открывает пост 6
        $this->assertTrue(EntryAccess::canView($postA, null));
        $this->assertFalse(EntryAccess::canView($postB, null));
    }
}
