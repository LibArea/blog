<?php

declare(strict_types=1);

namespace App\Services\OAuth;

use App\Bootstrap\ContainerFactory;
use App\Services\Settings\TypedSettings;

/**
 * Реестр провайдеров внешнего входа.
 *
 * Встроены Яндекс ID и VK ID; плагин добавляет свой провайдер в `register()`:
 *
 *     OAuthRegistry::register(new MyProvider());
 *
 * Провайдер попадает на страницы входа/регистрации и во вкладку «Вход через ID»,
 * если его `isEnabled()` возвращает true.
 */
final class OAuthRegistry
{
    /** @var array<string, OAuthProvider>|null */
    private static ?array $providers = null;

    public static function register(OAuthProvider $provider): void
    {
        $id = $provider->id();

        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $id)) {
            throw new \InvalidArgumentException('Некорректный id OAuth-провайдера: ' . $id);
        }

        self::init();

        if (isset(self::$providers[$id])) {
            throw new \InvalidArgumentException('OAuth-провайдер уже зарегистрирован: ' . $id);
        }

        self::$providers[$id] = $provider;
    }

    /** @return array<string, OAuthProvider> */
    public static function all(): array
    {
        self::init();

        return self::$providers ?? [];
    }

    public static function get(string $id): ?OAuthProvider
    {
        self::init();

        return self::$providers[$id] ?? null;
    }

    /** @return array<string, OAuthProvider> */
    public static function enabled(): array
    {
        return array_filter(self::all(), static fn (OAuthProvider $provider): bool => $provider->isEnabled());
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

        $settings = ContainerFactory::getSingleton(TypedSettings::class);
        if (!$settings instanceof TypedSettings) {
            throw new \RuntimeException('TypedSettings is not configured');
        }

        self::$providers = [
            YandexOAuthProvider::ID => new YandexOAuthProvider($settings),
            VkOAuthProvider::ID => new VkOAuthProvider($settings),
        ];
    }
}
