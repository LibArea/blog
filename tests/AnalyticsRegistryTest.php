<?php

declare(strict_types=1);

use App\Services\Analytics\AnalyticsProvider;
use App\Services\Analytics\AnalyticsRegistry;
use App\Services\Analytics\GoogleAnalyticsProvider;
use App\Services\Analytics\MetrikaProvider;
use PHPUnit\Framework\TestCase;

/**
 * Провайдеры аналитики: проверка идентификаторов, реестр и защита от дублей.
 */
final class AnalyticsRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        AnalyticsRegistry::reset();
    }

    protected function tearDown(): void
    {
        AnalyticsRegistry::reset();
    }

    public function testBuiltInsAreRegistered(): void
    {
        self::assertInstanceOf(MetrikaProvider::class, AnalyticsRegistry::get('metrika'));
        self::assertInstanceOf(GoogleAnalyticsProvider::class, AnalyticsRegistry::get('google'));
    }

    public function testMetrikaCounterValidation(): void
    {
        $provider = new MetrikaProvider();

        self::assertTrue($provider->isValid('12345678'));
        self::assertFalse($provider->isValid('abc'));
        self::assertFalse($provider->isValid('12'));
        self::assertStringContainsString('mc.yandex.ru', (string) $provider->scriptUrl('12345678'));
    }

    public function testGoogleCounterValidation(): void
    {
        $provider = new GoogleAnalyticsProvider();

        self::assertTrue($provider->isValid('G-ABC12345'));
        self::assertTrue($provider->isValid('UA-123456-1'));
        self::assertFalse($provider->isValid('ABC12345'));
        self::assertStringContainsString('googletagmanager.com', (string) $provider->scriptUrl('G-ABC12345'));
    }

    public function testCustomProviderAndDuplicateProtection(): void
    {
        $provider = new class () implements AnalyticsProvider {
            public function id(): string
            {
                return 'matomo';
            }
            public function label(): string
            {
                return 'settings.analytics_matomo';
            }
            public function counterLabel(): string
            {
                return 'settings.analytics_matomo_counter';
            }
            public function placeholder(): string
            {
                return 'https://matomo.example';
            }
            public function settingKey(): string
            {
                return 'analytics.matomo_url';
            }
            public function isValid(string $counterId): bool
            {
                return str_starts_with($counterId, 'https://');
            }
            public function scriptUrl(string $counterId): ?string
            {
                return $counterId . '/matomo.js';
            }
            public function hosts(): array
            {
                return ['script' => ['https://matomo.example'], 'connect' => []];
            }
        };

        AnalyticsRegistry::register($provider);

        self::assertSame($provider, AnalyticsRegistry::get('matomo'));
        self::assertArrayHasKey('matomo', AnalyticsRegistry::all());

        $this->expectException(InvalidArgumentException::class);
        AnalyticsRegistry::register($provider);
    }

    public function testInvalidProviderIdIsRejected(): void
    {
        $provider = new class () implements AnalyticsProvider {
            public function id(): string
            {
                return 'Bad Id';
            }
            public function label(): string
            {
                return 'x';
            }
            public function counterLabel(): string
            {
                return 'x';
            }
            public function placeholder(): string
            {
                return 'x';
            }
            public function settingKey(): string
            {
                return 'x';
            }
            public function isValid(string $counterId): bool
            {
                return true;
            }
            public function scriptUrl(string $counterId): ?string
            {
                return null;
            }
            public function hosts(): array
            {
                return ['script' => [], 'connect' => []];
            }
        };

        $this->expectException(InvalidArgumentException::class);
        AnalyticsRegistry::register($provider);
    }
}
