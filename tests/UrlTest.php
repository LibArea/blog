<?php

declare(strict_types=1);

use App\Services\Http\Url;
use PHPUnit\Framework\TestCase;

final class UrlTest extends TestCase
{
    private const BASE = 'http://example.test';

    protected function setUp(): void
    {
        // В CLI base() берётся из APP_URL; фиксируем, чтобы тесты не зависели от машины.
        putenv('APP_URL=' . self::BASE);
        $_SERVER['REQUEST_URI'] = '/';
    }

    public function testCurrentStripsQuery(): void
    {
        $_SERVER['REQUEST_URI'] = '/post?utm_source=news&gclid=abc';

        $this->assertSame(self::BASE . '/post', Url::current());
    }

    public function testCanonicalDropsTrackingParams(): void
    {
        $_SERVER['REQUEST_URI'] = '/post?utm_source=news&gclid=abc&ysclid=zzz&fbclid=x';

        $this->assertSame(self::BASE . '/post', Url::canonical());
    }

    public function testCanonicalKeepsPaginationDone(): void
    {
        $_SERVER['REQUEST_URI'] = '/category/php?sort=new&page=2';

        $this->assertSame(self::BASE . '/category/php?page=2', Url::canonical());
    }

    public function testCanonicalDropsFirstPageAndSearch(): void
    {
        $_SERVER['REQUEST_URI'] = '/archive?page=1';
        $this->assertSame(self::BASE . '/archive', Url::canonical());

        $_SERVER['REQUEST_URI'] = '/search?q=слово&page=3';
        $this->assertSame(self::BASE . '/search?page=3', Url::canonical());
    }

    public function testCanonicalKeepsOnlyPageAmongUnknownParams(): void
    {
        $_SERVER['REQUEST_URI'] = '/tag/x?ref=feed&from=button&page=4&utm_campaign=v2';

        $this->assertSame(self::BASE . '/tag/x?page=4', Url::canonical());
    }

    public function testAbsoluteFromAppUsesAppUrlIgnoringHost(): void
    {
        putenv('APP_URL=https://whitelabel.example');
        $_SERVER['HTTP_HOST'] = 'evil.example';
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['SERVER_PORT'] = 443;

        // Письмо должно указывать на APP_URL, а не на Host из запроса.
        $this->assertSame(
            'https://whitelabel.example/reset/abc123',
            Url::absoluteFromApp('/reset/abc123')
        );

        putenv('APP_URL=' . self::BASE);
        unset($_SERVER['HTTP_HOST'], $_SERVER['HTTPS'], $_SERVER['SERVER_PORT']);
    }

    public function testAbsoluteFromAppPassesAbsoluteUrlsThrough(): void
    {
        $this->assertSame(
            'https://other.example/path',
            Url::absoluteFromApp('https://other.example/path')
        );
    }

    public function testHostAllowedAcceptsAppUrlHost(): void
    {
        $this->assertTrue(Url::hostAllowed('example.test', []));
        $this->assertTrue(Url::hostAllowed('example.test:8443', []));
        $this->assertTrue(Url::hostAllowed('EXAMPLE.TEST', []));
    }

    public function testHostAllowedRejectsForeignHostWithoutPatterns(): void
    {
        $this->assertFalse(Url::hostAllowed('evil.test', []));
        $this->assertFalse(Url::hostAllowed('', []));
    }

    public function testHostAllowedMatchesConfiguredPatterns(): void
    {
        $patterns = ['/^mirror\.example$/'];

        $this->assertTrue(Url::hostAllowed('mirror.example', $patterns));
        $this->assertTrue(Url::hostAllowed('mirror.example:8080', $patterns));
        $this->assertFalse(Url::hostAllowed('evil.test', $patterns));
    }

    public function testHostAllowedWildcardPermitsAnyHost(): void
    {
        $this->assertTrue(Url::hostAllowed('anything.test', ['/^.+$/']));
    }
}
