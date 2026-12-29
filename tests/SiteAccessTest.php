<?php

declare(strict_types=1);

use App\Services\Access\SiteAccess;
use PHPUnit\Framework\TestCase;

/** Режим доступа к сайту: разбор режима, исключения и машинные пути. */
final class SiteAccessTest extends TestCase
{
    public function testNormalizedModeFallsBackToOpen(): void
    {
        self::assertSame('open', SiteAccess::normalizedMode('open'));
        self::assertSame('members', SiteAccess::normalizedMode('members'));
        self::assertSame('password', SiteAccess::normalizedMode('password'));
        self::assertSame('open', SiteAccess::normalizedMode('unknown'));
        self::assertSame('open', SiteAccess::normalizedMode(''));
    }

    public function testAllowedSystemPaths(): void
    {
        foreach (['/admin', '/admin/settings', '/login', '/logout', '/access', '/assets/app.js', '/uploads/a.png', '/healthz', '/favicon.ico', '/robots.txt', '/maintenance', '/lang/en'] as $path) {
            self::assertTrue(SiteAccess::pathAllowed($path), $path);
        }
        self::assertTrue(SiteAccess::pathAllowed('/plugin/demo/assets/app.js'));
        foreach ([
            '/plugin/robokassa/result',
            '/plugin/yookassa/webhook',
            '/newsletter/unsubscribe',
            '/newsletter/confirm',
        ] as $path) {
            self::assertTrue(SiteAccess::pathAllowed($path), $path);
        }
    }

    public function testPublicPathsAreNotAllowed(): void
    {
        foreach (['/', '/post', '/category/php', '/feed', '/api/posts', '/search'] as $path) {
            self::assertFalse(SiteAccess::pathAllowed($path), $path);
        }
        // Похожий префикс не считается исключением.
        self::assertFalse(SiteAccess::pathAllowed('/login-info'));
        self::assertFalse(SiteAccess::pathAllowed('/administrator'));
    }

    public function testMachinePaths(): void
    {
        self::assertTrue(SiteAccess::isMachinePath('/api/posts'));
        self::assertTrue(SiteAccess::isMachinePath('/feed'));
        self::assertTrue(SiteAccess::isMachinePath('/feed.json'));
        self::assertTrue(SiteAccess::isMachinePath('/sitemap.xml'));
        self::assertFalse(SiteAccess::isMachinePath('/post'));
    }
}
