<?php

declare(strict_types=1);

use App\Services\Security\SessionPolicy;
use PHPUnit\Framework\TestCase;

final class SessionPolicyTest extends TestCase
{
    public function testSecureRequestDetection(): void
    {
        $this->assertTrue(SessionPolicy::isSecureRequest(['HTTPS' => 'on']));
        $this->assertTrue(SessionPolicy::isSecureRequest(['HTTPS' => '1']));
        $this->assertTrue(SessionPolicy::isSecureRequest(['SERVER_PORT' => 443]));
        $this->assertTrue(SessionPolicy::isSecureRequest(['SERVER_PORT' => '443']));
        $this->assertFalse(SessionPolicy::isSecureRequest(['HTTPS' => 'off']));
        $this->assertFalse(SessionPolicy::isSecureRequest(['SERVER_PORT' => 80]));
        $this->assertFalse(SessionPolicy::isSecureRequest([]));
    }

    public function testApplySetsStrictFlags(): void
    {
        $before = [
            'session.use_strict_mode' => ini_get('session.use_strict_mode'),
            'session.cookie_secure' => ini_get('session.cookie_secure'),
            'session.cookie_httponly' => ini_get('session.cookie_httponly'),
            'session.cookie_samesite' => ini_get('session.cookie_samesite'),
        ];

        try {
            SessionPolicy::apply(true);
            $this->assertSame('1', ini_get('session.use_strict_mode'));
            $this->assertSame('1', ini_get('session.cookie_secure'));
            $this->assertSame('1', ini_get('session.cookie_httponly'));
            $this->assertSame('Lax', ini_get('session.cookie_samesite'));

            SessionPolicy::apply(false);
            $this->assertSame('0', ini_get('session.cookie_secure'));
            $this->assertSame('1', ini_get('session.use_strict_mode'));
        } finally {
            foreach ($before as $key => $value) {
                ini_set($key, (string) $value);
            }
        }
    }
}
