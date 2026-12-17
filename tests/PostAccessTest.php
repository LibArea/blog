<?php

declare(strict_types=1);

use App\Services\Content\PostAccess;
use PHPUnit\Framework\TestCase;

/** Видимость записи: нормализация, проверка доступа и пароль. */
final class PostAccessTest extends TestCase
{
    public function testNormalizeVisibilityFallsBackToPublic(): void
    {
        self::assertSame('public', PostAccess::normalizeVisibility('public'));
        self::assertSame('unlisted', PostAccess::normalizeVisibility('unlisted'));
        self::assertSame('members', PostAccess::normalizeVisibility('members'));
        self::assertSame('private', PostAccess::normalizeVisibility('private'));
        self::assertSame('password', PostAccess::normalizeVisibility('password'));
        self::assertSame('public', PostAccess::normalizeVisibility('unknown'));
        self::assertSame('public', PostAccess::normalizeVisibility(''));
    }

    public function testPublicAndUnlistedAreVisibleToGuests(): void
    {
        self::assertTrue(PostAccess::canView(['visibility' => 'public'], null));
        self::assertTrue(PostAccess::canView(['visibility' => 'unlisted'], null));
    }

    public function testMembersRequiresAuthenticatedUser(): void
    {
        $post = ['visibility' => 'members', 'author_id' => 5];

        self::assertFalse(PostAccess::canView($post, null));
        self::assertTrue(PostAccess::canView($post, ['id' => 9]));
    }

    public function testPrivateIsOnlyForAuthor(): void
    {
        // id=0 — чтобы проверка не обращалась к таблице соавторов (юнит-тест без БД).
        $post = ['visibility' => 'private', 'author_id' => 5, 'type' => 'post', 'id' => 0];

        self::assertFalse(PostAccess::canView($post, null));
        self::assertTrue(PostAccess::canView($post, ['id' => 5]));
        self::assertFalse(PostAccess::canView($post, ['id' => 9, 'role' => 'user', 'is_active' => 1]));
    }

    public function testPasswordDetectedAndVerified(): void
    {
        $hash = password_hash('secret', PASSWORD_DEFAULT);
        $post = ['visibility' => 'password', 'password_hash' => $hash, 'id' => 7];

        self::assertTrue(PostAccess::needsPassword($post));
        self::assertTrue(PostAccess::verifyPassword($post, 'secret'));
        self::assertFalse(PostAccess::verifyPassword($post, 'wrong'));

        self::assertFalse(PostAccess::needsPassword(['visibility' => 'public']));
        self::assertFalse(PostAccess::needsPassword(['visibility' => 'password', 'password_hash' => '']));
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

        self::assertFalse(PostAccess::canView($post, null));
        // Автор записи видит её без пароля.
        self::assertTrue(PostAccess::canView($post, ['id' => 5]));
    }
}
