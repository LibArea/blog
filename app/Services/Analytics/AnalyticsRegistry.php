<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Реестр провайдеров аналитики.
 *
 * Встроены Метрика и GA4; плагин добавляет свой провайдер в `register()`:
 *
 *     AnalyticsRegistry::register(new MatomoProvider());
 *
 * Провайдер попадает в админку и в CSP, если для него заполнен идентификатор.
 */
final class AnalyticsRegistry
{
    /** @var array<string, AnalyticsProvider>|null */
    private static ?array $providers = null;

    public static function register(AnalyticsProvider $provider): void
    {
        $id = $provider->id();

        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $id)) {
            throw new \InvalidArgumentException('Некорректный id провайдера аналитики: ' . $id);
        }

        self::init();

        if (isset(self::$providers[$id])) {
            throw new \InvalidArgumentException('Провайдер аналитики уже зарегистрирован: ' . $id);
        }

        self::$providers[$id] = $provider;
    }

    /** @return array<string, AnalyticsProvider> */
    public static function all(): array
    {
        self::init();

        $providers = self::$providers ?? [];
        ksort($providers);

        return $providers;
    }

    public static function get(string $id): ?AnalyticsProvider
    {
        self::init();

        return self::$providers[$id] ?? null;
    }

    /** Сбросить реестр (тесты; после сброса снова только встроенные). */
    public static function reset(): void
    {
        self::$providers = null;
    }

    private static function init(): void
    {
        if (self::$providers !== null) {
            return;
        }

        self::$providers = [
            'google' => new GoogleAnalyticsProvider(),
            'metrika' => new MetrikaProvider(),
        ];
    }
}
