<?php

declare(strict_types=1);

use App\Models\AccessGrant;
use App\Models\Taxonomy;
use App\Models\User;
use App\Models\UserQuery;
use App\Services\Security\ContentPolicy;
use App\Services\Security\Gate;
use App\Services\Security\SectionModerators;
use App\Models\EntryAuthor;
use App\Models\SectionModerator;
use App\Services\Content\EntryAccess;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';
require_once __DIR__ . '/Support/SessionMock.php';

/** Видимость записи: нормализация, проверка доступа и пароль. */
final class EntryAccessTest extends TestCase
{
    private function access(): EntryAccess
    {
        $db = new MockDatabase();
        $moderators = new SectionModerators(new SectionModerator($db));
        $gate = new Gate(new UserQuery($db), new User($db), $moderators);
        $policy = new ContentPolicy($gate, new Taxonomy($db), new EntryAuthor($db), $moderators);

        return new EntryAccess(new SessionMock(), new AccessGrant($db), new EntryAuthor($db), $policy);
    }

    public function testNormalizeVisibilityFallsBackToPublic(): void
    {
        self::assertSame('public', EntryAccess::normalizeVisibility('public'));
        self::assertSame('unlisted', EntryAccess::normalizeVisibility('unlisted'));
        self::assertSame('members', EntryAccess::normalizeVisibility('members'));
        self::assertSame('private', EntryAccess::normalizeVisibility('private'));
        self::assertSame('password', EntryAccess::normalizeVisibility('password'));
        self::assertSame('public', EntryAccess::normalizeVisibility('unknown'));
        self::assertSame('public', EntryAccess::normalizeVisibility(''));
    }

    public function testPublicAndUnlistedAreVisibleToGuests(): void
    {
        self::assertTrue($this->access()->canView(['visibility' => 'public'], null));
        self::assertTrue($this->access()->canView(['visibility' => 'unlisted'], null));
    }

    public function testMembersRequiresAuthenticatedUser(): void
    {
        $post = ['visibility' => 'members', 'author_id' => 5];

        self::assertFalse($this->access()->canView($post, null));
        self::assertTrue($this->access()->canView($post, ['id' => 9]));
    }

    public function testPrivateIsOnlyForAuthor(): void
    {
        // id=0 — чтобы проверка не обращалась к таблице соавторов (юнит-тест без БД).
        $post = ['visibility' => 'private', 'author_id' => 5, 'type' => 'post', 'id' => 0];

        self::assertFalse($this->access()->canView($post, null));
        self::assertTrue($this->access()->canView($post, ['id' => 5]));
        self::assertFalse($this->access()->canView($post, ['id' => 9, 'role' => 'user', 'is_active' => 1]));
    }

    public function testPasswordDetectedAndVerified(): void
    {
        $hash = password_hash('secret', PASSWORD_DEFAULT);
        $post = ['visibility' => 'password', 'password_hash' => $hash, 'id' => 7];

        self::assertTrue(EntryAccess::needsPassword($post));
        self::assertTrue(EntryAccess::verifyPassword($post, 'secret'));
        self::assertFalse(EntryAccess::verifyPassword($post, 'wrong'));

        self::assertFalse(EntryAccess::needsPassword(['visibility' => 'public']));
        self::assertFalse(EntryAccess::needsPassword(['visibility' => 'password', 'password_hash' => '']));
    }

    public function testPasswordIsNotViewableBeforeUnlock(): void
    {
        $post = [
            'id' => 7,
            'type' => 'post',
            'author_id' => 5,
            'visibility' => 'password',
            'password_hash' => password_hash('secret', PASSWORD_DEFAULT),
        ];

        self::assertFalse($this->access()->canView($post, null));
        // Автор записи видит её без пароля.
        self::assertTrue($this->access()->canView($post, ['id' => 5]));
    }
}
