<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/** Google Analytics 4: идентификатор G-XXXXXXX (старый UA- тоже принимаем). */
final class GoogleAnalyticsProvider implements AnalyticsProvider
{
    public function id(): string
    {
        return 'google';
    }

    public function label(): string
    {
        return 'settings.analytics_google';
    }

    public function counterLabel(): string
    {
        return 'settings.analytics_google_counter';
    }

    public function placeholder(): string
    {
        return 'G-XXXXXXXXXX';
    }

    public function settingKey(): string
    {
        return 'analytics.google_id';
    }

    public function isValid(string $counterId): bool
    {
        return (bool) preg_match('/^(G-[A-Z0-9]{4,}|UA-\d{4,}-\d+)$/i', $counterId);
    }

    public function scriptUrl(string $counterId): ?string
    {
        return 'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode($counterId);
    }

    public function hosts(): array
    {
        return [
            'script' => ['https://www.googletagmanager.com'],
            'connect' => ['https://www.google-analytics.com', 'https://region1.google-analytics.com'],
        ];
    }
}
