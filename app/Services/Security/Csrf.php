<?php

declare(strict_types=1);

namespace App\Services\Security;

/**
 * CSRF-защита без сессии (double-submit cookie).
 *
 * Токен = случайный nonce и HMAC-подпись от него. Он лежит в cookie `mts_csrf`
 * и в скрытом поле формы. Подпись не даёт подделать cookie (в том числе
 * с чужого поддомена), а сравнение с полем подтверждает, что форму отправил
 * именно владелец cookie.
 *
 * Зачем не сессия: страницы статей кэшируются, а токен, привязанный к сессии,
 * попал бы в общий кэш. Здесь токен живёт в cookie посетителя, поэтому HTML
 * можно отдавать из кэша.
 *
 * Если формы без JS (поле пустое), запрос принимается только когда cookie
 * валидна И Origin/Referer указывает на наш сайт: поддельная cookie не пройдёт
 * проверку подписи, а SameSite=Lax не отправит её с чужого сайта. Если браузер
 * не прислал ни Origin, ни Referer, источник не подтверждён — отказ.
 */
final class Csrf
{
    public const COOKIE = 'mts_csrf';

    /** Действующий токен: из cookie или новый (cookie при этом выставляется). */
    public static function token(): string
    {
        $current = (string) ($_COOKIE[self::COOKIE] ?? '');

        if (self::isValidToken($current)) {
            return $current;
        }

        $token = self::issue();

        if (!headers_sent()) {
            self::sendCookie($token);
        }
        $_COOKIE[self::COOKIE] = $token;

        return $token;
    }

    /** Выставить cookie, если её ещё нет. Нужно и для страниц из кэша. */
    public static function ensureCookie(): void
    {
        $current = (string) ($_COOKIE[self::COOKIE] ?? '');

        if (self::isValidToken($current)) {
            return;
        }

        $token = self::issue();

        if (!headers_sent()) {
            self::sendCookie($token);
        }
        $_COOKIE[self::COOKIE] = $token;
    }

    /**
     * Проверка формы.
     *
     * @param string|null $token значение поля csrf (может отсутствовать на кэшированной странице)
     */
    public static function validate(?string $token): bool
    {
        $cookie = (string) ($_COOKIE[self::COOKIE] ?? '');

        if (!self::isValidToken($cookie)) {
            return false;
        }

        $token = trim((string) $token);

        if ($token !== '') {
            return hash_equals($cookie, $token);
        }

        return self::sameOrigin();
    }

    /** Подпись токена: nonce . '.' . hmac(nonce). */
    private static function issue(): string
    {
        $nonce = bin2hex(random_bytes(16));

        return $nonce . '.' . self::sign($nonce);
    }

    private static function isValidToken(string $token): bool
    {
        if ($token === '' || substr_count($token, '.') !== 1) {
            return false;
        }

        [$nonce, $signature] = explode('.', $token, 2);

        if ($nonce === '' || $signature === '') {
            return false;
        }

        return hash_equals(self::sign($nonce), $signature);
    }

    private static function sign(string $nonce): string
    {
        return hash_hmac('sha256', $nonce, SigningKey::get());
    }

    private static function sendCookie(string $token): void
    {
        $secure = \App\Services\Security\SessionPolicy::isSecureRequest($_SERVER);

        setcookie(self::COOKIE, $token, [
            'expires' => 0,
            'path' => '/',
            'secure' => $secure,
            // Читается из JS, чтобы заполнить поле на кэшированной странице.
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Совпадает ли источник запроса с нашим хостом.
     *
     * Браузер присылает Origin на любой POST; если заголовка нет, источник не
     * подтверждён — отказываем. Раньше в этом случае запрос принимался, полагаясь
     * только на SameSite=Lax и подпись cookie, но для админки этого мало.
     */
    private static function sameOrigin(): bool
    {
        foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $header) {
            $value = trim((string) ($_SERVER[$header] ?? ''));
            if ($value === '') {
                continue;
            }

            $originHost = parse_url($value, PHP_URL_HOST);

            return is_string($originHost) && strcasecmp($originHost, self::appHost()) === 0;
        }

        return false;
    }

    /**
     * Ожидаемый хост: из APP_URL, иначе — из запроса.
     *
     * Сравнение с APP_URL не даёт подменить источник через заголовок Host
     * (обратный прокси, кэш, кривая конфигурация сервера).
     */
    private static function appHost(): string
    {
        $fromEnv = trim((string) (getenv('APP_URL') ?: ''));

        if ($fromEnv !== '') {
            $host = parse_url($fromEnv, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                return strtolower($host);
            }
        }

        return strtolower(self::requestHost());
    }

    private static function requestHost(): string
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $host = preg_replace('/:\d+$/', '', $host);

        return (string) $host;
    }
}
