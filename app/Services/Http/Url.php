<?php

declare(strict_types=1);

namespace App\Services\Http;

/**
 * Абсолютные адреса для sitemap, RSS, OpenGraph и canonical.
 *
 * Базовый адрес берётся из текущего запроса, если его хост разрешён
 * (`common.allowed.hosts` или APP_URL), иначе — из APP_URL.
 */
final class Url
{
    /** Настроенный адрес приложения из APP_URL (как записан) или пустая строка. */
    public static function appUrl(): string
    {
        return trim((string) (getenv('APP_URL') ?: ''));
    }

    /** База приложения из APP_URL (без завершающего слэша) — без Host запроса. */
    public static function appBase(): string
    {
        $fromEnv = self::appUrl();

        return $fromEnv !== '' ? rtrim($fromEnv, '/') : 'http://localhost';
    }

    /** Хост из APP_URL в нижнем регистре (без схемы и пути) или пустая строка. */
    public static function appHost(): string
    {
        $host = parse_url(self::appUrl(), PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : '';
    }

    /** Схема из APP_URL (`http`/`https`) или пустая строка. */
    public static function appScheme(): string
    {
        $scheme = parse_url(self::appUrl(), PHP_URL_SCHEME);

        return is_string($scheme) ? strtolower($scheme) : '';
    }

    public static function base(): string
    {
        $host = self::requestHost();

        // Адрес берём из запроса, только если хост разрешён: иначе canonical,
        // sitemap и RSS уедут на чужой Host. APP_URL — запасной вариант для CLI,
        // cron и неразрешённых хостов.
        if ($host !== '' && PHP_SAPI !== 'cli' && self::hostAllowed($host)) {
            $https = \App\Services\Security\SessionPolicy::isSecureRequest($_SERVER);

            return ($https ? 'https' : 'http') . '://' . $host;
        }

        return self::appBase();
    }

    /**
     * Разрешён ли хост для абсолютных адресов.
     *
     * Хост APP_URL разрешён всегда, остальные проверяются по маскам
     * `common.allowed.hosts` (как в проверке полных URL у HLEB).
     *
     * @param array<int, mixed>|null $patterns маски для тестов; по умолчанию из конфига
     */
    public static function hostAllowed(string $host, ?array $patterns = null): bool
    {
        $name = self::hostName($host);

        if ($name === '') {
            return false;
        }

        $appHost = self::hostName(self::appHost());

        if ($appHost !== '' && $name === $appHost) {
            return true;
        }

        $patterns ??= self::allowedHostPatterns();

        foreach ($patterns as $pattern) {
            if (is_string($pattern) && $pattern !== '' && @preg_match($pattern, $name) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Хост без порта и скобок IPv6, в нижнем регистре. */
    private static function hostName(string $host): string
    {
        $host = trim($host);

        if ($host === '') {
            return '';
        }

        if (preg_match('/^\[[0-9a-f:.]+\](:\d{1,5})?$/i', $host) === 1) {
            return strtolower((string) preg_replace('/^\[([^\]]+)\](?::\d+)?$/', '$1', $host));
        }

        return strtolower((string) preg_replace('/:\d+$/', '', $host));
    }

    /** @return array<int, mixed> */
    private static function allowedHostPatterns(): array
    {
        try {
            $patterns = \App\Models\RuntimeConfig::param('common', 'allowed.hosts');
        } catch (\Throwable) {
            return [];
        }

        return is_array($patterns) ? $patterns : [];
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
     * Путь контента с учётом будущего языкового префикса.
     *
     * Сейчас стратегия URL — none, поэтому путь возвращается как есть.
     * При включении content_i18n.url.strategy = prefix все ссылки контента
     * получат /{locale} в одном месте.
     */
    public static function content(string $path, ?string $locale = null): string
    {
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        if ($path === '' || $path[0] !== '/') {
            $path = '/' . ltrim($path, '/');
        }

        return \App\Services\I18n\ContentLocale::prefixPath($path, $locale);
    }

    /** Относительный URL записи (с языковым префиксом при стратегии prefix). */
    public static function post(string $slug, ?string $locale = null): string
    {
        return self::content('/' . ltrim($slug, '/'), $locale);
    }

    /** Относительный URL термина таксономии: /category/{slug}, /tag/{slug}. */
    public static function term(string $taxonomy, string $slug, ?string $locale = null): string
    {
        $taxonomy = trim($taxonomy, '/');

        return self::content('/' . $taxonomy . '/' . rawurlencode($slug), $locale);
    }

    /** Относительный URL страницы автора. */
    public static function author(string|int $idOrUsername, ?string $locale = null): string
    {
        $value = is_int($idOrUsername) ? (string) $idOrUsername : rawurlencode($idOrUsername);

        return self::content('/author/' . $value, $locale);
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
        return self::appBase() . '/' . ltrim($path, '/');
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
