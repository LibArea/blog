<?php

declare(strict_types=1);

namespace App\Services\Http;

/**
 * Абсолютные адреса для sitemap, RSS, OpenGraph и canonical.
 *
 * Базовый адрес берётся из APP_URL (.env), иначе собирается из текущего запроса.
 */
final class Url
{
    public static function base(): string
    {
        $host = self::requestHost();

        // Адрес берём из запроса: APP_URL — только запасной вариант для CLI и cron.
        // Иначе canonical, sitemap и RSS указывают на хост из .env, а не на сайт.
        if ($host !== '' && PHP_SAPI !== 'cli') {
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;

            return ($https ? 'https' : 'http') . '://' . $host;
        }

        $fromEnv = trim((string) (getenv('APP_URL') ?: ''));

        return $fromEnv !== '' ? rtrim($fromEnv, '/') : 'http://localhost';
    }

    /**
     * Host из заголовка запроса, если он выглядит как домен или IP.
     *
     * Возвращает пустую строку для мусора и попыток инъекции (CR/LF,
     * кавычки, пробелы): такой заголовок не должен попадать в ссылки
     * canonical/og/RSS.
     */
    private static function requestHost(): string
    {
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));

        if ($host === '') {
            return '';
        }

        // IPv6 в скобках: [::1] или [::1]:8080.
        if (preg_match('/^\[[0-9a-f:.]+\](:\d{1,5})?$/i', $host) === 1) {
            return $host;
        }

        if (preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:\d{1,5})?$/i', $host) !== 1) {
            return '';
        }

        $name = strtolower((string) preg_replace('/:\d+$/', '', $host));

        if (str_contains($name, '..') || str_starts_with($name, '.') || str_ends_with($name, '.')) {
            return '';
        }

        return $host;
    }

    public static function absolute(string $path): string
    {
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        return self::base() . '/' . ltrim($path, '/');
    }

    /**
     * Абсолютный адрес для писем: база всегда берётся из APP_URL и не зависит от
     * Host текущего запроса. Это защищает ссылки в письмах (сброс пароля,
     * подтверждение email, уведомления) от Host-header injection: даже если запрос
     * пришёл с чужим Host, получатель перейдёт на домен приложения, а не атакующего.
     */
    public static function absoluteFromApp(string $path): string
    {
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        // Базой всегда служит APP_URL; Host из запроса не участвует.
        $fromEnv = trim((string) (getenv('APP_URL') ?: ''));

        $base = $fromEnv !== '' ? rtrim($fromEnv, '/') : 'http://localhost';

        return $base . '/' . ltrim($path, '/');
    }

    /** Текущий адрес без query-строки — для canonical. */
    public static function current(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');

        return self::absolute($path);
    }

    /**
     * Адрес для canonical/og:url: путь плюс только значимый для индексации
     * query-параметр — пагинация `page`. Все отслеживающие параметры
     * (utm_*, gclid, fbclid, ysclid, q и пр.) отбрасываются, а страницы
     * пагинации кэнонизируются сами на себя, а не на первую.
     */
    public static function canonical(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $parts = (array) parse_url($uri);
        $path = isset($parts['path']) && $parts['path'] !== '' ? (string) $parts['path'] : '/';

        $keep = [];
        if (!empty($parts['query'])) {
            parse_str((string) $parts['query'], $query);
            $page = (int) ($query['page'] ?? 0);
            if ($page > 1) {
                $keep['page'] = $page;
            }
        }

        $url = self::absolute($path);

        return $keep !== [] ? $url . '?' . http_build_query($keep) : $url;
    }
}
