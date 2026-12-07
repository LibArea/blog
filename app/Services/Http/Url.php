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
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));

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

    public static function absolute(string $path): string
    {
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        return self::base() . '/' . ltrim($path, '/');
    }

    /** Текущий адрес без query-строки — для canonical. */
    public static function current(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');

        return self::absolute($path);
    }
}
