<?php

declare(strict_types=1);

namespace App\Services\Security;

require_once __DIR__ . '/TrustedProxy.php';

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

        if ((int) ($server['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }

        return self::proxyForwardedHttps($server);
    }

    /**
     * За TLS-терминатором запрос к PHP приходит по HTTP, а исходный протокол
     * клиента передаётся в X-Forwarded-Proto. Заголовку верим, только если
     * соединение пришло с адреса из TRUSTED_PROXIES.
     *
     * @param array<string, mixed> $server
     */
    private static function proxyForwardedHttps(array $server): bool
    {
        $remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
        if ($remote === '' || !TrustedProxy::isTrusted($remote)) {
            return false;
        }

        $proto = (string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '');
        if ($proto === '') {
            return false;
        }

        // Цепочка прокси: первый (слева) — протокол исходного запроса клиента.
        return strtolower(trim(explode(',', $proto)[0])) === 'https';
    }

    /**
     * HttpOnly, SameSite=Lax, Secure на HTTPS и строгий режим сессии:
     * идентификатор, которого сервер не выдавал, не принимается.
     */
    public static function apply(bool $secure): void
    {
        // После отправки заголовков session.* уже не изменить — не шумим предупреждениями.
        if (headers_sent()) {
            return;
        }

        ini_set('session.cookie_httponly', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_samesite', 'Lax');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.cookie_secure', $secure ? '1' : '0');
    }
}
