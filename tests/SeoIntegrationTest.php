<?php

declare(strict_types=1);

use App\Services\Seo\IndexNow;
use App\Services\Seo\YandexSpeller;
use App\Services\Seo\YandexWebmaster;
use PHPUnit\Framework\TestCase;

/** SEO-интеграции: безопасные проверки без обращения к внешним API. */
final class SeoIntegrationTest extends TestCase
{
    public function testIndexNowKeyValidationAndGeneration(): void
    {
        self::assertTrue(IndexNow::validKey('abcDEF123-45'));
        self::assertFalse(IndexNow::validKey('short'));
        self::assertFalse(IndexNow::validKey('bad key'));
        self::assertFalse(IndexNow::validKey(str_repeat('a', 129)));

        $key = IndexNow::generateKey();
        self::assertSame(32, strlen($key));
        self::assertTrue(IndexNow::validKey($key));
    }

    public function testSpellerStripsEditorHtml(): void
    {
        self::assertSame(
            'Атличный текст ссылка',
            YandexSpeller::plainText('<b>Атличный</b> текст <a href="https://example.com/foo">ссылка</a>')
        );
        self::assertSame('Цитата &lt;b&gt;', YandexSpeller::plainText('<p>Цитата &amp;lt;b&amp;gt;</p>'));
        self::assertSame('', YandexSpeller::plainText('<p> </p>'));
    }

    public function testSpellerSkipsEmptyText(): void
    {
        $result = YandexSpeller::check('   ');

        self::assertTrue($result['ok']);
        self::assertSame([], $result['errors']);
    }

    public function testWebmasterWithoutTokenIsNotConfigured(): void
    {
        self::assertFalse(YandexWebmaster::configured());
    }
}
