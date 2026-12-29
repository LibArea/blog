<?php

declare(strict_types=1);

use App\Services\Content\EntryAccess;
use PHPUnit\Framework\TestCase;

/** Видимость записи: нормализация, проверка доступа и пароль. */
final class EntryAccessTest extends TestCase
{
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
        self::assertTrue(EntryAccess::canView(['visibility' => 'public'], null));
        self::assertTrue(EntryAccess::canView(['visibility' => 'unlisted'], null));
    }

    public function testMembersRequiresAuthenticatedUser(): void
    {
        $post = ['visibility' => 'members', 'author_id' => 5];

        self::assertFalse(EntryAccess::canView($post, null));
        self::assertTrue(EntryAccess::canView($post, ['id' => 9]));
    }

    public function testPrivateIsOnlyForAuthor(): void
    {
        // id=0 — чтобы проверка не обращалась к таблице соавторов (юнит-тест без БД).
        $post = ['visibility' => 'private', 'author_id' => 5, 'type' => 'post', 'id' => 0];

        self::assertFalse(EntryAccess::canView($post, null));
        self::assertTrue(EntryAccess::canView($post, ['id' => 5]));
        self::assertFalse(EntryAccess::canView($post, ['id' => 9, 'role' => 'user', 'is_active' => 1]));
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

        self::assertFalse(EntryAccess::canView($post, null));
        // Автор записи видит её без пароля.
        self::assertTrue(EntryAccess::canView($post, ['id' => 5]));
    }
}
