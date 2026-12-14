<?php

/**
 * Глобальные хелперы приложения (функции).
 *
 * Подключается через config/system.php → 'custom.function.files' => ['/app/helpers.php'].
 * Доступны во всех шаблонах и контроллерах после инициализации контейнера.
 */

declare(strict_types=1);

use App\Models\Settings;
use Hleb\Static\Settings as HlebSettings;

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
            return (string) Settings::get('site.name', HlebSettings::main('app.name') ?? 'Мой блог');
        } catch (\Throwable) {
            return 'Мой блог';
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
