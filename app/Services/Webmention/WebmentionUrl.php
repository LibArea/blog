<?php

declare(strict_types=1);

namespace App\Services\Webmention;

/**
 * Нормализация и разрешение адресов для Webmention.
 */
final class WebmentionUrl
{
    /** Привести URL к каноническому виду (http/https, без якоря). */
    public static function normalize(string $url): string
    {
        $url = trim($url);
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return '';
        }

        $parts = (array) parse_url($url);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $path = (string) ($parts['path'] ?? '');
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . (string) $parts['query'] : '';

        $url = $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($path !== '' ? $path : '/') . $query;

        // Колонки source/target — varchar(500).
        return mb_strlen($url) <= 500 ? $url : '';
    }

    /** Привести абсолютный адрес к нормальному виду относительно базового. */
    public static function resolve(string $base, string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }
        if (str_starts_with($url, '//')) {
            $scheme = (string) (parse_url($base, PHP_URL_SCHEME) ?: 'https');

            return $scheme . ':' . $url;
        }

        $parts = (array) parse_url($base);

        if (str_starts_with($url, '/')) {
            return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '')
                . (isset($parts['port']) ? ':' . $parts['port'] : '') . $url;
        }

        $path = (string) ($parts['path'] ?? '/');
        $dir = str_contains($path, '/') ? substr($path, 0, (int) strrpos($path, '/') + 1) : '/';

        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '') . $dir . $url;
    }
}
