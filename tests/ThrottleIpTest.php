<?php

declare(strict_types=1);

use App\Services\Security\Throttle;
use PHPUnit\Framework\TestCase;

final class ThrottleIpTest extends TestCase
{
    private string|false $previous = false;

    protected function setUp(): void
    {
        $this->previous = getenv('TRUSTED_PROXIES');
        putenv('TRUSTED_PROXIES=');
    }

    protected function tearDown(): void
    {
        putenv('TRUSTED_PROXIES=' . ($this->previous === false ? '' : $this->previous));
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);
    }

    public function testWithoutProxyRemoteAddressIsUsed(): void
    {
        $_SERVER['REMOTE_ADDR'] = '198.51.100.7';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

        $this->assertSame('198.51.100.7', Throttle::ip());
    }

    public function testForwardedAddressIsTakenOnlyFromTrustedProxy(): void
    {
        putenv('TRUSTED_PROXIES=10.0.0.1,10.0.0.5');
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9, 10.0.0.5';

        $this->assertSame('203.0.113.9', Throttle::ip());
    }

    public function testUntrustedProxyIgnoresForwardedHeader(): void
    {
        putenv('TRUSTED_PROXIES=10.0.0.1');
        $_SERVER['REMOTE_ADDR'] = '198.51.100.7';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

        $this->assertSame('198.51.100.7', Throttle::ip());
    }

    public function testTrustedProxyFromCidr(): void
    {
        putenv('TRUSTED_PROXIES=10.0.0.0/8,192.168.0.0/16');
        $_SERVER['REMOTE_ADDR'] = '10.5.6.7';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';

        $this->assertSame('198.51.100.7', Throttle::ip());
    }

    public function testTrustedProxyIpv6(): void
    {
        putenv('TRUSTED_PROXIES=2001:db8::/32');
        $_SERVER['REMOTE_ADDR'] = '2001:db8::1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';

        $this->assertSame('198.51.100.7', Throttle::ip());
    }

    public function testInvalidForwardedValueFallsBack(): void
    {
        putenv('TRUSTED_PROXIES=10.0.0.1');
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = 'not-an-ip';

        $this->assertSame('10.0.0.1', Throttle::ip());
    }
}
