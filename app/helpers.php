<?php

/**
 * Глобальные хелперы приложения (функции).
 *
 * Подключается через config/system.php → 'custom.function.files' => ['/app/helpers.php'].
 * Доступны во всех шаблонах и контроллерах после инициализации контейнера.
 */

declare(strict_types=1);

use App\Models\RuntimeConfig;
use App\Models\Settings;
use App\Services\I18n\TranslatorService;

if (!function_exists('setting')) {
    /**
     * Настройка сайта из БД (`setting('site.name', 'по умолчанию')`).
     */
    function setting(string $key, mixed $default = null): mixed
    {
        try {
            return Settings::get($key, $default);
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
        try {
            $name = Settings::get('site.name', RuntimeConfig::main('app.name'));
            if (is_string($name) && trim($name) !== '') {
                return $name;
            }
        } catch (\Throwable) {
            // Ниже — перевод по умолчанию.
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
            return (bool) Settings::get('site.registration_enabled', true);
        } catch (\Throwable) {
            return false;
        }
    }
}
