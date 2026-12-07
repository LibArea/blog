<?php

declare(strict_types=1);

namespace App\Services\Session;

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

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
    }
}
