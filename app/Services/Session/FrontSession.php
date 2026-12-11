<?php

declare(strict_types=1);

namespace App\Services\Session;

use App\Services\Auth\AuthService;

/**
 * Явный старт сессии на страницах, где есть формы.
 *
 * Анонимные посетители не получают cookie сессии (см. config/main.php),
 * чтобы их страницы можно было кэшировать. Но там, где выводится форма
 * с CSRF-токеном или проверяется вход, сессия нужна — её и запускаем.
 */
final class FrontSession
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;

        // Долгий вход: не сбрасываем срок cookie до «до закрытия браузера»
        // на страницах с формами (см. AuthService::REMEMBER_FLAG_COOKIE).
        $remember = !empty($_COOKIE[AuthService::REMEMBER_FLAG_COOKIE]);

        session_set_cookie_params([
            'lifetime' => $remember ? AuthService::REMEMBER_SECONDS : 0,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
    }
}
