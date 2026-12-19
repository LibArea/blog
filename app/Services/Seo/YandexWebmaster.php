<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Services\Http\Url;

/**
 * Яндекс Вебмастер API v4: проверка подключения, отправка sitemap,
 * диагностика сайта и переобход страниц.
 */
final class YandexWebmaster
{
    private const BASE = 'https://api.webmaster.yandex.net/v4';

    private const TIMEOUT = 8;

    private static ?int $userIdCache = null;

    public static function token(): string
    {
        try {
            return trim((string) \App\Repositories\SettingsLocator::get()->get('seo.webmaster_token', ''));
        } catch (\Throwable) {
            return '';
        }
    }

    public static function configured(): bool
    {
        return self::token() !== '';
    }

    public static function hostIdSetting(): string
    {
        try {
            return trim((string) \App\Repositories\SettingsLocator::get()->get('seo.webmaster_host_id', ''));
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @return array{ok:bool,error:string,host_id:string,host_url:string,verified:bool}
     */
    public static function check(): array
    {
        $host = self::resolveHostId();
        if (!$host['ok']) {
            return ['ok' => false, 'error' => $host['error'], 'host_id' => '', 'host_url' => '', 'verified' => false];
        }

        $userId = self::resolveUserId();
        if (!$userId['ok']) {
            return ['ok' => false, 'error' => $userId['error'], 'host_id' => '', 'host_url' => '', 'verified' => false];
        }

        $result = self::request('GET', '/user/' . $userId['user_id'] . '/hosts/' . rawurlencode($host['host_id']) . '/');
        if (!$result['ok']) {
            return ['ok' => false, 'error' => $result['error'], 'host_id' => $host['host_id'], 'host_url' => '', 'verified' => false];
        }

        $data = $result['data'];

        return [
            'ok' => true,
            'error' => '',
            'host_id' => (string) ($data['host_id'] ?? $host['host_id']),
            'host_url' => (string) ($data['unicode_host_url'] ?? $data['ascii_host_url'] ?? ''),
            'verified' => (bool) ($data['verified'] ?? true),
        ];
    }

    /**
     * @return array{ok:bool,error:string,sitemap_url:string,already:bool}
     */
    public static function submitSitemap(): array
    {
        $target = self::resolveHost();
        if (!$target['ok']) {
            return ['ok' => false, 'error' => $target['error'], 'sitemap_url' => '', 'already' => false];
        }

        $sitemap = route_absolute('sitemap');
        $result = self::request(
            'POST',
            '/user/' . $target['user_id'] . '/hosts/' . rawurlencode($target['host_id']) . '/user-added-sitemaps',
            ['url' => $sitemap]
        );

        if ($result['ok']) {
            return ['ok' => true, 'error' => '', 'sitemap_url' => $sitemap, 'already' => false];
        }

        if ($result['status'] === 409 || (string) ($result['data']['error_code'] ?? '') === 'SITEMAP_ALREADY_ADDED') {
            return ['ok' => true, 'error' => '', 'sitemap_url' => $sitemap, 'already' => true];
        }

        return ['ok' => false, 'error' => $result['error'], 'sitemap_url' => $sitemap, 'already' => false];
    }

    /**
     * @return array{ok:bool,error:string,problems:array<string, mixed>}
     */
    public static function diagnostics(): array
    {
        $target = self::resolveHost();
        if (!$target['ok']) {
            return ['ok' => false, 'error' => $target['error'], 'problems' => []];
        }

        $result = self::request(
            'GET',
            '/user/' . $target['user_id'] . '/hosts/' . rawurlencode($target['host_id']) . '/diagnostics/'
        );

        if (!$result['ok']) {
            return ['ok' => false, 'error' => $result['error'], 'problems' => []];
        }

        $problems = $result['data']['problems'] ?? [];

        return [
            'ok' => true,
            'error' => '',
            'problems' => is_array($problems) ? $problems : [],
        ];
    }

    /**
     * @return array{ok:bool,error:string,task_id:string,quota:int,already:bool}
     */
    public static function recrawl(string $url): array
    {
        $target = self::resolveHost();
        if (!$target['ok']) {
            return ['ok' => false, 'error' => $target['error'], 'task_id' => '', 'quota' => 0, 'already' => false];
        }

        $result = self::request(
            'POST',
            '/user/' . $target['user_id'] . '/hosts/' . rawurlencode($target['host_id']) . '/recrawl/queue',
            ['url' => $url]
        );

        if ($result['ok']) {
            return [
                'ok' => true,
                'error' => '',
                'task_id' => (string) ($result['data']['task_id'] ?? ''),
                'quota' => (int) ($result['data']['quota_remainder'] ?? 0),
                'already' => false,
            ];
        }

        if ($result['status'] === 409 || (string) ($result['data']['error_code'] ?? '') === 'URL_ALREADY_ADDED') {
            return ['ok' => true, 'error' => '', 'task_id' => '', 'quota' => 0, 'already' => true];
        }

        return ['ok' => false, 'error' => $result['error'], 'task_id' => '', 'quota' => 0, 'already' => false];
    }

    /**
     * @return array{ok:true,user_id:int}|array{ok:false,error:string}
     */
    private static function resolveUserId(): array
    {
        if (self::$userIdCache === null) {
            $result = self::request('GET', '/user/');
            if (!$result['ok']) {
                return ['ok' => false, 'error' => $result['error']];
            }
            $userId = (int) ($result['data']['user_id'] ?? 0);
            if ($userId <= 0) {
                return ['ok' => false, 'error' => 'В ответе Вебмастера нет user_id.'];
            }
            self::$userIdCache = $userId;
        }

        return ['ok' => true, 'user_id' => self::$userIdCache];
    }

    /**
     * @return array{ok:true,host_id:string}|array{ok:false,error:string}
     */
    private static function resolveHostId(): array
    {
        $configured = self::hostIdSetting();
        if ($configured !== '') {
            return ['ok' => true, 'host_id' => $configured];
        }

        $userId = self::resolveUserId();
        if (!$userId['ok']) {
            return ['ok' => false, 'error' => $userId['error']];
        }

        $result = self::request('GET', '/user/' . $userId['user_id'] . '/hosts/');
        if (!$result['ok']) {
            return ['ok' => false, 'error' => $result['error']];
        }

        $hosts = $result['data']['hosts'] ?? [];
        $siteHost = strtolower(Url::appHost());
        if ($siteHost === '') {
            return ['ok' => false, 'error' => 'Не задан APP_URL сайта.'];
        }

        if (is_array($hosts)) {
            foreach ($hosts as $host) {
                if (!is_array($host)) {
                    continue;
                }
                $hostId = (string) ($host['host_id'] ?? '');
                $url = (string) ($host['unicode_host_url'] ?? $host['ascii_host_url'] ?? '');
                $parsed = $url !== '' ? parse_url($url, PHP_URL_HOST) : null;
                $candidate = is_string($parsed) && $parsed !== '' ? strtolower($parsed) : '';
                if ($hostId !== '' && ($candidate === $siteHost || stripos($hostId, $siteHost) !== false)) {
                    return ['ok' => true, 'host_id' => $hostId];
                }
            }
        }

        return ['ok' => false, 'error' => 'Сайт не найден в Вебмастере — укажите host-id в настройках SEO.'];
    }

    /**
     * @return array{ok:bool,error:string,user_id:int,host_id:string}
     */
    private static function resolveHost(): array
    {
        $userId = self::resolveUserId();
        if (!$userId['ok']) {
            return ['ok' => false, 'error' => $userId['error'], 'user_id' => 0, 'host_id' => ''];
        }
        $hostId = self::resolveHostId();
        if (!$hostId['ok']) {
            return ['ok' => false, 'error' => $hostId['error'], 'user_id' => 0, 'host_id' => ''];
        }

        return ['ok' => true, 'error' => '', 'user_id' => $userId['user_id'], 'host_id' => $hostId['host_id']];
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array{ok:bool,status:int,data:array<string, mixed>,error:string}
     */
    private static function request(string $method, string $path, ?array $body = null): array
    {
        $token = self::token();
        if ($token === '') {
            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'Не задан OAuth-токен Яндекс Вебмастера.'];
        }

        $url = self::BASE . $path;
        $headers = [
            'Authorization: OAuth ' . $token,
            'Accept: application/json',
        ];
        if ($body !== null) {
            $encoded = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (!is_string($encoded)) {
                return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'Не удалось собрать запрос.'];
            }
        } else {
            $encoded = '';
        }

        $status = 0;
        $response = '';
        $transportError = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'curl_init failed'];
            }
            $headers[] = 'Content-Type: application/json; charset=utf-8';
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_POSTFIELDS => $method !== 'GET' ? $encoded : null,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => self::TIMEOUT,
                CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            ]);
            $result = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($result === false) {
                $transportError = (string) curl_error($ch);
            } else {
                $response = (string) $result;
            }
            curl_close($ch);
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => $method,
                    'header' => implode("\r\n", $headers) . ($body !== null ? "\r\nContent-Type: application/json; charset=utf-8" : ''),
                    'content' => $body !== null ? $encoded : '',
                    'timeout' => self::TIMEOUT,
                    'ignore_errors' => true,
                ],
            ]);
            $result = @file_get_contents($url, false, $context);
            if ($result === false) {
                $transportError = 'request failed';
            } else {
                $response = (string) $result;
            }
            if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m) === 1) {
                $status = (int) $m[1];
            }
        }

        $data = json_decode($response, true);
        $data = is_array($data) ? $data : [];

        if ($transportError !== '') {
            return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => $transportError];
        }
        if ($status < 200 || $status >= 300) {
            $error = (string) ($data['error_message'] ?? $data['error_code'] ?? ('HTTP ' . $status));
            if ($status === 401 || $status === 403) {
                $error .= ' Проверьте OAuth-токен и права Вебмастера.';
            }

            return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => $error];
        }

        return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => ''];
    }

    public static function resetCache(): void
    {
        self::$userIdCache = null;
    }
}
