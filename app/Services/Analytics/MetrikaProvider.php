<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/** Яндекс.Метрика: номер счётчика из личного кабинета. */
final class MetrikaProvider implements AnalyticsProvider
{
    public function id(): string
    {
        return 'metrika';
    }

    public function label(): string
    {
        return 'settings.analytics_metrika';
    }

    public function counterLabel(): string
    {
        return 'settings.analytics_metrika_counter';
    }

    public function placeholder(): string
    {
        return '12345678';
    }

    public function settingKey(): string
    {
        return 'analytics.metrika_id';
    }

    public function isValid(string $counterId): bool
    {
        return (bool) preg_match('/^\d{5,12}$/', $counterId);
    }

    public function scriptUrl(string $counterId): ?string
    {
        return 'https://mc.yandex.ru/metrika/tag.js';
    }

    public function hosts(): array
    {
        return [
            'script' => ['https://mc.yandex.ru'],
            'connect' => ['https://mc.yandex.ru'],
        ];
    }
}
