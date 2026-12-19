<?php

/**
 * Глобальные хелперы приложения (функции).
 *
 * Подключается через config/system.php → 'custom.function.files' => ['/app/helpers.php'].
 * Доступны во всех шаблонах и контроллерах после инициализации контейнера.
 */

declare(strict_types=1);

use App\Models\RuntimeConfig;
use App\Repositories\SettingsLocator;
use App\Services\I18n\TranslatorService;

if (!function_exists('setting')) {
    /**
     * Настройка сайта из TypedSettings (`setting('site.name', 'по умолчанию')`).
     */
    function setting(string $key, mixed $default = null): mixed
    {
        try {
            return SettingsLocator::get()->get($key, $default);
        } catch (\Throwable) {
            return $default;
        }
    }
}

if (!function_exists('app_name')) {
    /**
     * Название сайта: настройка `site.name`, иначе `app.name` из конфига.
     */
    function app_name(): string
    {
        $name = setting('site.name', RuntimeConfig::main('app.name'));
        if (is_string($name) && trim($name) !== '') {
            return $name;
        }

        try {
            return TranslatorService::instance()->t('common.default_site_name');
        } catch (\Throwable) {
            return 'My Blog';
        }
    }
}

if (!function_exists('registration_enabled')) {
    /**
     * Включена ли регистрация читателей.
     */
    function registration_enabled(): bool
    {
        try {
            return SettingsLocator::get()->bool('site.registration_enabled');
        } catch (\Throwable) {
            return false;
        }
    }
}

if (!function_exists('route')) {
    /**
     * Адрес по имени маршрута через генератор Hleb2.
     *
     * @param array<string, scalar> $params
     */
    function route(string $name, array $params = [], string $method = 'get'): string
    {
        return \Hleb\Static\Router::url($name, $params, true, strtolower($method));
    }
}

if (!function_exists('content_route')) {
    /**
     * Публичный контентный маршрут с учётом языка контента.
     *
     * @param array<string, scalar> $params
     */
    function content_route(string $name, array $params = [], string $method = 'get', ?string $locale = null): string
    {
        return route(\App\Services\I18n\ContentLocale::routeName($name, $locale), $params, $method);
    }
}

if (!function_exists('route_absolute')) {
    /**
     * Полный адрес по имени маршрута для писем и внешних ссылок.
     *
     * @param array<string, scalar> $params
     */
    function route_absolute(string $name, array $params = [], string $method = 'get'): string
    {
        return \App\Services\Http\Url::absoluteFromApp(route($name, $params, $method));
    }
}
