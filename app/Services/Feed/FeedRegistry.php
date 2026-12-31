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
    private ?array $providers = null;

    public function __construct(private readonly LatestFeed $latestFeed)
    {
    }

    public function register(FeedProvider $provider): void
    {
        $id = $provider->id();

        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $id)) {
            throw new \InvalidArgumentException('Некорректный id ленты: ' . $id);
        }

        $this->init();

        if (isset($this->providers[$id])) {
            throw new \InvalidArgumentException('Лента уже зарегистрирована: ' . $id);
        }

        $this->providers[$id] = $provider;
    }

    /** @return array<string, FeedProvider> */
    public function all(): array
    {
        $this->init();

        $providers = $this->providers ?? [];
        uasort($providers, static function (FeedProvider $a, FeedProvider $b): int {
            return [$a->priority(), $a->id()] <=> [$b->priority(), $b->id()];
        });

        return $providers;
    }

    public function get(string $id): ?FeedProvider
    {
        $this->init();

        return $this->providers[$id] ?? null;
    }

    public function default(): FeedProvider
    {
        $this->init();

        return $this->providers[self::DEFAULT] ?? $this->latestFeed;
    }

    /** Сбросить реестр (тесты; после сброса снова только встроенная лента). */
    public function reset(): void
    {
        $this->providers = null;
    }

    private function init(): void
    {
        if ($this->providers !== null) {
            return;
        }

        $this->providers = [self::DEFAULT => $this->latestFeed];
    }
}
