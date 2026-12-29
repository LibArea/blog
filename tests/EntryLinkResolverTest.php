<?php

declare(strict_types=1);

use App\Models\Db;
use App\Repositories\SettingsLocator;
use App\Services\Content\EntryTypes;
use App\Services\EditorJs\EntryLinkResolver;
use App\Services\I18n\ContentLocale;
use PHPUnit\Framework\TestCase;

final class EntryLinkResolverTest extends TestCase
{
    protected function tearDown(): void
    {
        Db::setAdapter(null);
        SettingsLocator::reset();
        EntryTypes::forget();
    }
    public function testParsesRelativePathWithQuery(): void
    {
        $parsed = EntryLinkResolver::parse('/interesting-post?utm_source=test#comments');

        self::assertSame('interesting-post', $parsed['slug'] ?? null);
        self::assertSame(ContentLocale::current(), $parsed['locale'] ?? null);
    }

    public function testParsesAbsoluteLinkOfCurrentSite(): void
    {
        $base = rtrim(\App\Services\Http\Url::base(), '/');
        $parsed = EntryLinkResolver::parse($base . '/interesting-post');

        self::assertSame('interesting-post', $parsed['slug'] ?? null);
    }

    public function testParsesBareSlug(): void
    {
        $parsed = EntryLinkResolver::parse('interesting-post');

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
        EntryTypes::forget();

        $parsed = EntryLinkResolver::parse('/questions/primer-voprosa');

        self::assertSame('primer-voprosa', $parsed['slug'] ?? null);
    }

    public function testRejectsForeignAndDangerousLinks(): void
    {
        self::assertNull(EntryLinkResolver::parse('https://evil.example/interesting-post'));
        self::assertNull(EntryLinkResolver::parse('//evil.example/interesting-post'));
        self::assertNull(EntryLinkResolver::parse('javascript:alert(1)'));
        self::assertNull(EntryLinkResolver::parse('/category/interesting-post'));
        self::assertNull(EntryLinkResolver::parse('/'));
    }
}
