<?php

declare(strict_types=1);

use App\Services\OAuth\OAuthProvider;
use App\Services\OAuth\OAuthRegistry;
use App\Services\OAuth\OAuthService;
use App\Services\OAuth\VkOAuthProvider;
use App\Services\OAuth\YandexOAuthProvider;
use PHPUnit\Framework\TestCase;

/** Реестр OAuth-провайдеров и встроенные Яндекс ID / VK ID. */
final class OAuthProvidersTest extends TestCase
{
    protected function setUp(): void
    {
        OAuthRegistry::reset();
    }

    protected function tearDown(): void
    {
        OAuthRegistry::reset();
    }

    public function testBuiltInProvidersAreRegistered(): void
    {
        $all = OAuthRegistry::all();

        self::assertArrayHasKey('yandex', $all);
        self::assertArrayHasKey('vk', $all);
        self::assertInstanceOf(YandexOAuthProvider::class, $all['yandex']);
        self::assertInstanceOf(VkOAuthProvider::class, $all['vk']);
        self::assertSame('yandex', $all['yandex']->id());
        self::assertSame('vk', $all['vk']->id());
    }

    public function testPluginCanRegisterProvider(): void
    {
        $provider = new class () implements OAuthProvider {
            public function id(): string
            {
                return 'custom';
            }

            public function label(): string
            {
                return 'custom.label';
            }

            public function settings(): array
            {
                return [];
            }

            public function isEnabled(): bool
            {
                return true;
            }

            public function authorizationUrl(string $state, string $redirectUri, string $codeVerifier): string
            {
                return 'https://example.test/oauth?state=' . rawurlencode($state);
            }

            public function fetchUser(string $code, string $redirectUri, string $codeVerifier, array $params = []): ?array
            {
                return ['id' => '1', 'email' => null, 'name' => null, 'email_verified' => false];
            }
        };

        OAuthRegistry::register($provider);

        self::assertSame($provider, OAuthRegistry::get('custom'));
        self::assertSame(['custom'], array_keys(OAuthRegistry::enabled()));
    }

    public function testDuplicateAndInvalidProviderIdsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        OAuthRegistry::register($this->providerWithId('yandex'));
    }

    public function testInvalidProviderIdIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        OAuthRegistry::register($this->providerWithId('bad id'));
    }

    public function testProviderSettingsDescribeAllFields(): void
    {
        $yandex = new YandexOAuthProvider(SettingsFactory::make());
        $vk = new VkOAuthProvider(SettingsFactory::make());

        foreach ([$yandex, $vk] as $provider) {
            self::assertNotEmpty($provider->settings());
            foreach ($provider->settings() as $field) {
                foreach (['key', 'type', 'label', 'help', 'placeholder', 'default'] as $key) {
                    self::assertArrayHasKey($key, $field);
                }
            }
        }

        self::assertArrayHasKey('enabled', $yandex->settings());
        self::assertArrayHasKey('client_id', $yandex->settings());
        self::assertArrayHasKey('client_secret', $yandex->settings());
        self::assertArrayHasKey('enabled', $vk->settings());
        self::assertArrayHasKey('client_id', $vk->settings());
        self::assertArrayHasKey('service_token', $vk->settings());
    }

    public function testBuiltInProvidersAreDisabledWithoutSettings(): void
    {
        // В юнит-тестах база недоступна — провайдеры должны тихо считаться выключенными.
        self::assertFalse((new YandexOAuthProvider(SettingsFactory::make()))->isEnabled());
        self::assertFalse((new VkOAuthProvider(SettingsFactory::make()))->isEnabled());
    }

    public function testAuthorizationUrlsUsePkceAndFixedEndpoints(): void
    {
        $verifier = 'test-code-verifier-0123456789abcdefghijklmnopqrstuvwxyz';

        $yandex = (new YandexOAuthProvider(SettingsFactory::make()))->authorizationUrl('state123', 'https://example.test/cb', $verifier);
        self::assertStringStartsWith('https://oauth.yandex.ru/authorize?', $yandex);
        self::assertStringContainsString('code_challenge_method=S256', $yandex);
        self::assertStringContainsString('state=state123', $yandex);
        self::assertStringContainsString('redirect_uri=' . rawurlencode('https://example.test/cb'), $yandex);

        $vk = (new VkOAuthProvider(SettingsFactory::make()))->authorizationUrl('state123', 'https://example.test/cb', $verifier);
        self::assertStringStartsWith('https://id.vk.ru/authorize?', $vk);
        self::assertStringContainsString('code_challenge_method=S256', $vk);
        self::assertStringContainsString('scope=email', $vk);
        self::assertStringContainsString('state=state123', $vk);
    }

    public function testCodeChallengeMatchesRfc7636S256(): void
    {
        $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
        self::assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', OAuthService::codeChallenge($verifier));
    }

    public function testRedirectUriPointsToCallbackRoute(): void
    {
        self::assertStringEndsWith('/oauth/vk/callback', OAuthService::redirectUri('vk'));
    }

    private function providerWithId(string $id): OAuthProvider
    {
        return new class ($id) implements OAuthProvider {
            public function __construct(private readonly string $id)
            {
            }

            public function id(): string
            {
                return $this->id;
            }

            public function label(): string
            {
                return 'label';
            }

            public function settings(): array
            {
                return [];
            }

            public function isEnabled(): bool
            {
                return false;
            }

            public function authorizationUrl(string $state, string $redirectUri, string $codeVerifier): string
            {
                return '';
            }

            public function fetchUser(string $code, string $redirectUri, string $codeVerifier, array $params = []): ?array
            {
                return null;
            }
        };
    }
}
