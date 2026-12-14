<?php

declare(strict_types=1);

namespace App\Services\Security;

/**
 * Флаги cookie и режима сессии PHP.
 *
 * Ставятся до `session_start()` из точек входа (`public/index.php`,
 * `public/install.php`), поэтому класс подключается там явно, а не через
 * автозагрузчик.
 */
final class SessionPolicy
{
    /**
     * Запрос пришёл по HTTPS.
     *
     * @param array<string, mixed> $server
     */
    public static function isSecureRequest(array $server): bool
    {
        $https = strtolower(trim((string) ($server['HTTPS'] ?? '')));

        if ($https !== '' && $https !== 'off') {
            return true;
        }

        return (int) ($server['SERVER_PORT'] ?? 0) === 443;
    }

    /**
     * HttpOnly, SameSite=Lax, Secure на HTTPS и строгий режим сессии:
     * идентификатор, которого сервер не выдавал, не принимается.
     */
    public static function apply(bool $secure): void
    {
        ini_set('session.cookie_httponly', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_samesite', 'Lax');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.cookie_secure', $secure ? '1' : '0');
    }
}
