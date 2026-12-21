<?php

declare(strict_types=1);

use App\Services\EditorJs\InlineHtml;
use App\Services\EditorJs\TextSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Санитизация URL в контенте EditorJS: только http(s), mailto (в рендере)
 * и относительные пути от одного слэша.
 */
final class EditorJsUrlSanitizerTest extends TestCase
{
    /** @return list<array{0: string}> */
    public static function rejectedUrls(): array
    {
        return [
            ['//evil.example/pixel'],
            ['//evil.example'],
            ['/\\evil.example'],
            ["/\tevil.example"],
            ["java\tscript:alert(1)"],
            ['javascript:alert(1)'],
            ['data:text/html,<script>alert(1)</script>'],
            ['vbscript:msgbox(1)'],
        ];
    }

    #[DataProvider('rejectedUrls')]
    public function testRejectsProtocolRelativeAndDangerousUrls(string $url): void
    {
        $this->assertSame('', InlineHtml::cleanUrl($url));
        $this->assertSame('', TextSanitizer::url($url));
    }

    public function testAllowsRegularUrls(): void
    {
        foreach (['https://example.com/a', 'http://example.com', '/uploads/a.webp', '../page', './file'] as $url) {
            $this->assertSame($url, InlineHtml::cleanUrl($url), $url);
            $this->assertSame($url, TextSanitizer::url($url), $url);
        }

        $this->assertSame('mailto:user@example.com', InlineHtml::cleanUrl('mailto:user@example.com'));
        $this->assertSame('', TextSanitizer::url('mailto:user@example.com'));
    }
}
