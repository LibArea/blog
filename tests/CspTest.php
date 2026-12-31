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

        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-[^']+';/", $policy);
        $this->assertStringNotContainsString('unsafe-inline', $this->scriptPart($policy));
        $this->assertStringContainsString("frame-src 'self';", $policy);
        $this->assertStringContainsString("connect-src 'self';", $policy);
        $this->assertStringContainsString("worker-src 'self';", $policy);
        $this->assertStringContainsString("object-src 'none';", $policy);
        $this->assertStringContainsString("base-uri 'self'", $policy);
        $this->assertStringContainsString("form-action 'self';", $policy);
        $this->assertStringContainsString("frame-ancestors 'none'", $policy);
    }

    public function testDebugAllowsInlineScripts(): void
    {
        $policy = Csp::policy(true);

        $script = $this->scriptPart($policy);
        $this->assertStringContainsString("script-src 'self' 'nonce-", $script);
        $this->assertStringContainsString("'unsafe-inline'", $script);
    }

    public function testExtraSourcesAreAppended(): void
    {
        $policy = Csp::policy(
            false,
            ['https://captcha.example'],
            ['https://captcha.example'],
            ['https://analytics.example']
        );

        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-[^']+' https:\/\/captcha\.example;/", $policy);
        $this->assertStringContainsString("frame-src 'self' https://captcha.example;", $policy);
        $this->assertStringContainsString("connect-src 'self' https://analytics.example;", $policy);
    }

    public function testFormActionSourcesAreAppended(): void
    {
        $policy = Csp::policy(
            false,
            [],
            [],
            [],
            ['https://auth.robokassa.ru', 'https://yoomoney.ru']
        );

        $this->assertStringContainsString(
            "form-action 'self' https://auth.robokassa.ru https://yoomoney.ru;",
            $policy
        );
    }

    public function testEveryLayoutProvidesNonceMetaAndHelper(): void
    {
        $root = dirname(__DIR__);
        foreach ([
            'themes/default/layout.twig',
            'themes/default/layout-bare.twig',
            'themes/default/admin/layout.twig',
            'themes/habra/layout.twig',
            'themes/journal/layout.twig',
            'themes/minimal/layout.twig',
            'themes/notebook/layout.twig',
        ] as $layout) {
            $html = (string) file_get_contents($root . '/' . $layout);
            $this->assertStringContainsString('<meta name="csp-nonce" content="{{ csp_nonce() }}">', $html, $layout);
            $this->assertStringContainsString("asset('js/csp-nonce.js')", $html, $layout);
        }
    }

    public function testCspNonceHelperExposesThirdPartyHook(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/csp-nonce.js');

        $this->assertStringContainsString('window.CspNonce', $js);
        $this->assertStringContainsString('meta[name="csp-nonce"]', $js);
        $this->assertStringContainsString('document.createElement', $js);
        $this->assertStringContainsString('styleConfig', $js);
        $this->assertStringContainsString("tag !== 'style' && tag !== 'script'", $js);
    }

    private function scriptPart(string $policy): string
    {
        if (preg_match('/script-src[^;]*/', $policy, $m) === 1) {
            return $m[0];
        }

        return '';
    }
}
