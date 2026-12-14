<?php

declare(strict_types=1);

use App\Services\Security\Csp;
use PHPUnit\Framework\TestCase;

/**
 * Единая CSP: строгая в production и с дополнительными источниками капчи/аналитики.
 */
final class CspTest extends TestCase
{
    public function testProductionPolicyIsStrict(): void
    {
        $policy = Csp::policy(false);

        $this->assertStringContainsString("script-src 'self';", $policy);
        $this->assertStringNotContainsString('unsafe-inline', $this->scriptPart($policy));
        $this->assertStringContainsString("frame-src 'self';", $policy);
        $this->assertStringContainsString("connect-src 'self';", $policy);
        $this->assertStringContainsString("worker-src 'self';", $policy);
        $this->assertStringContainsString("object-src 'none';", $policy);
        $this->assertStringContainsString("base-uri 'self'", $policy);
        $this->assertStringContainsString("frame-ancestors 'none'", $policy);
    }

    public function testDebugAllowsInlineScripts(): void
    {
        $policy = Csp::policy(true);

        $this->assertStringContainsString("script-src 'self' 'unsafe-inline'", $policy);
    }

    public function testExtraSourcesAreAppended(): void
    {
        $policy = Csp::policy(
            false,
            ['https://captcha.example'],
            ['https://captcha.example'],
            ['https://analytics.example']
        );

        $this->assertStringContainsString("script-src 'self' https://captcha.example;", $policy);
        $this->assertStringContainsString("frame-src 'self' https://captcha.example;", $policy);
        $this->assertStringContainsString("connect-src 'self' https://analytics.example;", $policy);
    }

    private function scriptPart(string $policy): string
    {
        if (preg_match('/script-src[^;]*/', $policy, $m) === 1) {
            return $m[0];
        }

        return '';
    }
}
