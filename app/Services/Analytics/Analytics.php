<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Включённые счётчики аналитики, их CSP-домены и HTML-маркер для шапки.
 *
 * Настройка считается включённой, если идентификатор заполнен и проходит
 * проверку провайдера. Один и тот же провайдер нельзя включить дважды.
 */
final class Analytics
{
    /**
     * @return array<int, array{provider: string, id: string, src: string}>
     */
    public static function enabled(): array
    {
        $items = [];

        foreach (AnalyticsRegistry::all() as $provider) {
            try {
                $counterId = trim((string) \App\Repositories\SettingsLocator::get()->get($provider->settingKey(), ''));
            } catch (\Throwable) {
                continue;
            }

            if ($counterId === '' || !$provider->isValid($counterId)) {
                continue;
            }

            $src = $provider->scriptUrl($counterId);
            if ($src === null) {
                continue;
            }

            $items[] = [
                'provider' => $provider->id(),
                'id' => $counterId,
                'src' => $src,
            ];
        }

        return $items;
    }

    /**
     * Домены для script-src и connect-src включённых провайдеров.
     *
     * @return array{script: array<int, string>, connect: array<int, string>}
     */
    public static function cspSources(): array
    {
        $sources = ['script' => [], 'connect' => []];

        foreach (AnalyticsRegistry::all() as $provider) {
            try {
                $counterId = trim((string) \App\Repositories\SettingsLocator::get()->get($provider->settingKey(), ''));
            } catch (\Throwable) {
                continue;
            }

            if ($counterId === '' || !$provider->isValid($counterId)) {
                continue;
            }

            $hosts = $provider->hosts();
            $sources['script'] = array_merge($sources['script'], $hosts['script']);
            $sources['connect'] = array_merge($sources['connect'], $hosts['connect']);
        }

        $sources['script'] = array_values(array_unique($sources['script']));
        $sources['connect'] = array_values(array_unique($sources['connect']));

        return $sources;
    }

    /** Маркер и загрузчик счётчиков; пустая строка, если аналитика выключена. */
    public static function head(): string
    {
        $items = self::enabled();

        if ($items === []) {
            return '';
        }

        $json = json_encode(
            $items,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        if (!is_string($json)) {
            return '';
        }

        $file = dirname(__DIR__, 3) . '/public/assets/js/analytics.js';
        $version = is_file($file) ? (int) filemtime($file) : 1;

        return '<div id="analytics" data-analytics="'
            . htmlspecialchars($json, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '" hidden></div>'
            . '<script src="/assets/js/analytics.js?v=' . $version . '" defer></script>';
    }
}
