<?php

declare(strict_types=1);

namespace App\Bootstrap\Events;

use Hleb\Base\Event;
use Hleb\Constructor\Attributes\Dependency;
use Hleb\Static\Response;

#[Dependency]
final class ControllerEvent extends Event
{
    /**
     * Перед вызовом метода контроллера: загружаем активные плагины (однократно),
     * чтобы их хуки были доступны во время обработки запроса.
     */
    public function before(string $class, string $method, array $arguments): array|false
    {
        $this->container->plugins()->boot();

        if ($this->maintenanceBlocked()) {
            \Hleb\Static\Redirect::to('/maintenance');
        }

        return $arguments;
    }

    /**
     * Режим обслуживания: закрываем публичную часть, кроме заглушки, статики и админки.
     * Администратор видит сайт как обычно.
     */
    private function maintenanceBlocked(): bool
    {
        try {
            if (!\App\Models\Settings::flag('service.maintenance')) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

        foreach (['/maintenance', '/admin', '/login', '/register', '/logout', '/assets', '/uploads', '/install.php'] as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return false;
            }
        }

        try {
            $auth = new \App\Services\Auth\AuthService();
            $user = $auth->user();

            return $user === null || !\App\Models\User::isAdmin($user);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Глобальная политика безопасности HTTP-заголовков.
     *
     * Применяется к ответу каждого HTML-контроллера:
     *   - X-Frame-Options: DENY            — запрет встраивания во фреймы (clickjacking)
     *   - X-Content-Type-Options: nosniff   — запрет переопределения MIME-типа
     *   - Referrer-Policy: strict-origin-when-cross-origin
     *   - Permissions-Policy: ограничение чувствительных возможностей браузера
     *   - Content-Security-Policy: CSP
     *   - HSTS (только по HTTPS)
     */
    public function after(string $class, string $method, mixed &$result): void
    {
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;

        Response::setHeader('X-Frame-Options', 'DENY');
        Response::setHeader('X-Content-Type-Options', 'nosniff');
        Response::setHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        Response::setHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $debugOn = filter_var(getenv('APP_DEBUG') ?: 'true', FILTER_VALIDATE_BOOL);
        $cspScriptSrc = $debugOn ? "'self' 'unsafe-inline'" : "'self'";

        // Домены капчи разрешаем, только если она настроена и включена.
        $frameSrc = "'self'";
        $connectSrc = "'self'";
        try {
            $captchaSources = \App\Services\Security\Captcha::cspSources();
            if ($captchaSources !== []) {
                $cspScriptSrc .= ' ' . implode(' ', $captchaSources['script']);
                $frameSrc .= ' ' . implode(' ', $captchaSources['frame']);
                $connectSrc .= ' ' . implode(' ', $captchaSources['connect']);
            }
        } catch (\Throwable) {
            // Настройки недоступны — оставляем строгий CSP.
        }

        Response::setHeader(
            'Content-Security-Policy',
            "default-src 'self'; "
            . "img-src 'self' data: https:; "
            . "style-src 'self' 'unsafe-inline'; "
            . "script-src $cspScriptSrc; "
            . "frame-src $frameSrc; "
            . "connect-src $connectSrc; "
            . "base-uri 'self'; form-action 'self'; frame-ancestors 'none'"
        );

        if ($secure) {
            Response::setHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        // Демо-стенд не должен попадать в поиск.
        try {
            if (\App\Models\Settings::flag('service.demo')) {
                Response::setHeader('X-Robots-Tag', 'noindex, nofollow');
            }
        } catch (\Throwable) {
            // Настройки недоступны — заголовок просто не ставим.
        }
    }
}
