<?php

declare(strict_types=1);

namespace App\Services\Feed;

/**
 * Реестр лент главной страницы.
 *
 * Встроенная лента — «свежее». Плагины добавляют свои (например, «горячее»)
 * в `register()`:
 *
 *     FeedRegistry::register(new HotFeed());
 *
 * Выбор идёт через `?sort=<id>`; неизвестный id — встроенная лента.
 */
final class FeedRegistry
{
    /** Идентификатор встроенной ленты. */
    public const DEFAULT = 'latest';

    /** @var array<string, FeedProvider>|null */
    private static ?array $providers = null;

    public static function register(FeedProvider $provider): void
    {
        $id = $provider->id();

        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $id)) {
            throw new \InvalidArgumentException('Некорректный id ленты: ' . $id);
        }

        self::init();

        if (isset(self::$providers[$id])) {
            throw new \InvalidArgumentException('Лента уже зарегистрирована: ' . $id);
        }

        self::$providers[$id] = $provider;
    }

    /** @return array<string, FeedProvider> */
    public static function all(): array
    {
        self::init();

        $providers = self::$providers ?? [];
        uasort($providers, static function (FeedProvider $a, FeedProvider $b): int {
            return [$a->priority(), $a->id()] <=> [$b->priority(), $b->id()];
        });

        return $providers;
    }

    public static function get(string $id): ?FeedProvider
    {
        self::init();

        return self::$providers[$id] ?? null;
    }

    public static function default(): FeedProvider
    {
        self::init();

        return self::$providers[self::DEFAULT] ?? new LatestFeed();
    }

    /** Сбросить реестр (тесты; после сброса снова только встроенная лента). */
    public static function reset(): void
    {
        self::$providers = null;
    }

    private static function init(): void
    {
        if (self::$providers !== null) {
            return;
        }

        self::$providers = [self::DEFAULT => new LatestFeed()];
    }
}
