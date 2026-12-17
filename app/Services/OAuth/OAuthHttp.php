<?php

declare(strict_types=1);

namespace App\Services\OAuth;

/**
 * Небольшой HTTP-клиент для OAuth-провайдеров.
 *
 * Эндпоинты всегда задаются кодом провайдера (не пользователем), поэтому
 * отдельная защита от SSRF здесь не нужна. Ответ разбирается как JSON;
 * сетевые ошибки и не-2xx коды возвращаются в виде массива, а не исключения.
 */
final class OAuthHttp
{
    private const TIMEOUT = 10;

    /**
     * POST с телом application/x-www-form-urlencoded.
     *
     * @param array<string, string> $params
     * @return array{ok: bool, status: int, data: array<string, mixed>, error: string}
     */
    public static function postForm(string $url, array $params): array
    {
        return self::request('POST', $url, ['Content-Type: application/x-www-form-urlencoded'], http_build_query($params, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * GET JSON с произвольными заголовками.
     *
     * @param list<string> $headers
     * @return array{ok: bool, status: int, data: array<string, mixed>, error: string}
     */
    public static function getJson(string $url, array $headers = []): array
    {
        return self::request('GET', $url, array_merge($headers, ['Accept: application/json']), null);
    }

    public static function log(string $message): void
    {
        try {
            $dir = dirname(__DIR__, 3) . '/storage/logs';
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents($dir . '/oauth.log', '[' . date('c') . '] ' . $message . PHP_EOL, FILE_APPEND);
        } catch (\Throwable) {
            // Логирование не должно ломать вход.
        }
    }

    /**
     * @param list<string> $headers
     * @return array{ok: bool, status: int, data: array<string, mixed>, error: string}
     */
    private static function request(string $method, string $url, array $headers, ?string $body): array
    {
        $status = 0;
        $response = '';
        $transportError = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'curl_init failed'];
            }

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => self::TIMEOUT,
                CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            ]);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }

            $result = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($result === false) {
                $transportError = (string) curl_error($ch);
            } else {
                $response = (string) $result;
            }
            curl_close($ch);
        } else {
            $headerLines = implode("\r\n", $headers);
            $context = stream_context_create([
                'http' => [
                    'method' => $method,
                    'header' => $headerLines,
                    'content' => $body ?? '',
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
            $error = (string) ($data['error_description'] ?? $data['error'] ?? $data['message'] ?? ('HTTP ' . $status));

            return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => $error];
        }

        return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => ''];
    }
}
