<?php

declare(strict_types=1);

use App\Services\Security\Csrf;
use PHPUnit\Framework\TestCase;

final class CsrfTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER['HTTP_HOST'] = 'myblog-hleb2.local';
        unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER']);
        $_COOKIE = [];
    }

    public function testTokenHasSignedFormat(): void
    {
        $token = Csrf::token();

        $this->assertSame(1, substr_count($token, '.'));
        $this->assertSame($token, $_COOKIE[Csrf::COOKIE]);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}\.[a-f0-9]{64}$/', $token);
    }

    public function testValidTokenMatchesCookie(): void
    {
        $token = Csrf::token();
        $_COOKIE[Csrf::COOKIE] = $token;

        $this->assertTrue(Csrf::validate($token));
    }

    public function testForgedTokenRejected(): void
    {
        $token = Csrf::token();
        $_COOKIE[Csrf::COOKIE] = $token;

        $this->assertFalse(Csrf::validate('deadbeef.bad'));
        $this->assertFalse(Csrf::validate($token . 'x'));
    }

    public function testTokenWithoutCookieRejected(): void
    {
        $token = Csrf::token();

        $_COOKIE = [];

        $this->assertFalse(Csrf::validate($token));
    }

    public function testEmptyFieldWithForeignOriginRejected(): void
    {
        Csrf::token();
        $_SERVER['HTTP_ORIGIN'] = 'http://evil.example';

        $this->assertFalse(Csrf::validate(''));
    }

    public function testEmptyFieldWithOwnOriginAccepted(): void
    {
        Csrf::token();
        $_SERVER['HTTP_ORIGIN'] = 'http://myblog-hleb2.local';

        $this->assertTrue(Csrf::validate(''));
    }

    public function testRefererIsUsedWhenOriginMissing(): void
    {
        Csrf::token();
        $_SERVER['HTTP_REFERER'] = 'http://evil.example/page';

        $this->assertFalse(Csrf::validate(''));
    }

    public function testEmptyFieldWithoutOriginRejected(): void
    {
        Csrf::token();

        $this->assertFalse(Csrf::validate(''));
    }

    public function testRefererOwnHostAccepted(): void
    {
        Csrf::token();
        $_SERVER['HTTP_REFERER'] = 'http://myblog-hleb2.local/forgot';

        $this->assertTrue(Csrf::validate(''));
    }

    public function testHttpsCookieUsesHostPrefix(): void
    {
        $_SERVER['HTTPS'] = 'on';

        $this->assertSame('__Host-mts_csrf', Csrf::cookieName());

        $token = Csrf::token();

        $this->assertSame($token, $_COOKIE['__Host-mts_csrf']);
        $this->assertArrayNotHasKey('mts_csrf', $_COOKIE);
        $this->assertTrue(Csrf::validate($token));
    }

    public function testLegacyCookieAcceptedDuringMigration(): void
    {
        $_SERVER['HTTPS'] = 'on';

        $token = Csrf::token();
        // Токен выпущен до перехода на __Host-: cookie лежит под прежним именем.
        $_COOKIE = ['mts_csrf' => $token];

        $this->assertSame($token, Csrf::token());
        $this->assertTrue(Csrf::validate($token));
    }

    public function testHttpCookieKeepsPlainName(): void
    {
        $this->assertSame('mts_csrf', Csrf::cookieName());
    }
}
