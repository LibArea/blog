<?php

/**
 * Глобальные хелперы приложения (функции).
 *
 * Подключается через config/system.php → 'custom.function.files' => ['/app/helpers.php'].
 * Доступны во всех шаблонах и контроллерах после инициализации контейнера.
 */

declare(strict_types=1);

use App\Bootstrap\ContainerFactory;
use App\Models\RuntimeConfig;
use App\Models\UrlRouter;
use App\Repositories\SettingsLocator;
use App\Services\Auth\AuthService;
use App\Services\Hooks\HookManager;
use App\Services\Hooks\Hooks;
use App\Services\I18n\TranslatorService;
use App\Services\Security\ContentPolicy;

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
        $default = null;
        try {
            $default = RuntimeConfig::main('app.name');
        } catch (\Throwable) {
            // Конфиг фреймворка недоступен вне приложения — работает только настройка БД.
        }

        $name = setting('site.name', $default);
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
     * Адрес по имени маршрута через контракт App\Contracts\UrlRouter.
     *
     * @param array<string, scalar> $params
     */
    function route(string $name, array $params = [], string $method = 'get'): string
    {
        return UrlRouter::route($name, $params, $method);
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

if (!function_exists('plugin_route')) {
    /**
     * Адрес по имени маршрута плагина.
     *
     * Имя можно передавать как `plugin.feeds.subscribe` или кратко `feeds.subscribe`;
     * для POST-маршрутов обязательно указывать метод `'post'`.
     *
     * @param array<string, scalar> $params
     */
    function plugin_route(string $name, array $params = [], string $method = 'get'): string
    {
        $routeName = str_starts_with($name, 'plugin.') ? $name : 'plugin.' . $name;

        return route($routeName, $params, $method);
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

if (!function_exists('new_post_url')) {
    /**
     * Ссылка «Новая запись» для шапки публичной части.
     *
     * По умолчанию ведёт в редактор ядра при наличии content.create или
     * content.edit. Плагины могут переопределить ссылку фильтром `post.new_url`.
     */
    function new_post_url(): string
    {
        $url = '';

        try {
            $user = AuthService::current();
            $userId = (int) ($user['id'] ?? 0);
            $policy = ContainerFactory::getSingleton(ContentPolicy::class);

            if ($user !== null && $userId > 0
                && $policy instanceof ContentPolicy
                && $policy->canCreateType('post', $userId, $user)
            ) {
                try {
                    $url = route('admin.entries.create');
                } catch (\Throwable) {
                    $url = '/admin/entries/create';
                }
            }

            $hooks = ContainerFactory::getSingleton(HookManager::class);
            if (!$hooks instanceof HookManager) {
                return $url;
            }

            $filtered = $hooks->applyFilters(Hooks::FILTER_ENTRY_NEW_URL, $url);

            return is_string($filtered) ? $filtered : $url;
        } catch (\Throwable) {
            return $url;
        }
    }
}

if (!function_exists('post_edit_url')) {
    /**
     * Ссылка редактирования записи для её автора, соавтора или редактора.
     *
     * Права проверяются через ContentPolicy; плагины могут переопределить
     * ссылку фильтром `post.edit_url`.
     *
     * @param array<string, mixed>|null $post
     */
    function post_edit_url(?array $post = null): string
    {
        $url = '';

        if ($post !== null) {
            $postId = (int) ($post['id'] ?? 0);
            if ($postId > 0) {
                try {
                    $user = AuthService::current();
                    $userId = (int) ($user['id'] ?? 0);
                    $policy = ContainerFactory::getSingleton(ContentPolicy::class);
                    if ($user !== null && $userId > 0
                        && $policy instanceof ContentPolicy
                        && $policy->canManagePost($post, $userId, $user)
                    ) {
                        $type = (string) ($post['type'] ?? 'post');
                        $url = match ($type) {
                            'post' => '/admin/entries/' . $postId . '/edit',
                            'page' => '/admin/pages/' . $postId . '/edit',
                            default => '/admin/type/' . rawurlencode($type) . '/' . $postId . '/edit',
                        };
                    }
                } catch (\Throwable) {
                    $url = '';
                }
            }
        }

        try {
            $hooks = ContainerFactory::getSingleton(HookManager::class);
            if (!$hooks instanceof HookManager) {
                return $url;
            }

            $filtered = $hooks->applyFilters(Hooks::FILTER_ENTRY_EDIT_URL, $url, $post);

            return is_string($filtered) ? $filtered : $url;
        } catch (\Throwable) {
            return $url;
        }
    }
}
