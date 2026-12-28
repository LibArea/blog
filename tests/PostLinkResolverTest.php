<?php

declare(strict_types=1);

use App\Models\Db;
use App\Repositories\SettingsLocator;
use App\Services\Content\PostTypes;
use App\Services\EditorJs\PostLinkResolver;
use App\Services\I18n\ContentLocale;
use PHPUnit\Framework\TestCase;

final class PostLinkResolverTest extends TestCase
{
    protected function tearDown(): void
    {
        Db::setAdapter(null);
        SettingsLocator::reset();
        PostTypes::forget();
    }
    public function testParsesRelativePathWithQuery(): void
    {
        $parsed = PostLinkResolver::parse('/interesting-post?utm_source=test#comments');

        self::assertSame('interesting-post', $parsed['slug'] ?? null);
        self::assertSame(ContentLocale::current(), $parsed['locale'] ?? null);
    }

    public function testParsesAbsoluteLinkOfCurrentSite(): void
    {
        $base = rtrim(\App\Services\Http\Url::base(), '/');
        $parsed = PostLinkResolver::parse($base . '/interesting-post');

        self::assertSame('interesting-post', $parsed['slug'] ?? null);
    }

    public function testParsesBareSlug(): void
    {
        $parsed = PostLinkResolver::parse('interesting-post');

        self::assertSame('interesting-post', $parsed['slug'] ?? null);
    }

    public function testParsesRouteOfPublicType(): void
    {
        Db::setAdapter(new MockDatabase([
            'SELECT `setting_key`' => [
                ['setting_key' => 'types.question.public', 'setting_value' => '1'],
            ],
        ]));
        SettingsLocator::reset();
        PostTypes::forget();

        $parsed = PostLinkResolver::parse('/questions/primer-voprosa');

        self::assertSame('primer-voprosa', $parsed['slug'] ?? null);
    }

    public function testRejectsForeignAndDangerousLinks(): void
    {
        self::assertNull(PostLinkResolver::parse('https://evil.example/interesting-post'));
        self::assertNull(PostLinkResolver::parse('//evil.example/interesting-post'));
        self::assertNull(PostLinkResolver::parse('javascript:alert(1)'));
        self::assertNull(PostLinkResolver::parse('/category/interesting-post'));
        self::assertNull(PostLinkResolver::parse('/'));
    }
}
