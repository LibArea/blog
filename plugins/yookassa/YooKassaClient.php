<?php

declare(strict_types=1);

namespace Plugins\YooKassa;

/**
 * HTTP-клиент API ЮKassa.
 *
 * Базовый адрес и пути всегда заданы кодом, поэтому отдельная защита от SSRF
 * здесь не нужна. Ошибки сети и не-2xx коды возвращаются массивом.
 */
final class YooKassaClient
{
    public const BASE_URL = 'https://api.yookassa.ru';

    private const TIMEOUT = 15;

    /** @var \Closure(string, string, list<string>, string): array{status:int, body:string, error?:string}|null */
    private ?\Closure $transport;

    /**
     * @param \Closure(string, string, list<string>, string): array{status:int, body:string, error?:string}|null $transport
     */
    public function __construct(
        private readonly string $shopId,
        private readonly string $secretKey,
        ?\Closure $transport = null
    ) {
        $this->transport = $transport;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array{ok: bool, status: int, data: array<string, mixed>, error: string}
     */
    public function request(string $method, string $path, ?array $payload = null, ?string $idempotenceKey = null): array
    {
        $url = self::BASE_URL . '/' . ltrim($path, '/');
        $body = '';
        if ($payload !== null) {
            $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'JSON encoding failed'];
            }
            $body = $encoded;
        }

        $headers = [
            'Accept: application/json',
            'Authorization: Basic ' . base64_encode($this->shopId . ':' . $this->secretKey),
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($idempotenceKey !== null && $idempotenceKey !== '') {
            $headers[] = 'Idempotence-Key: ' . $idempotenceKey;
        }

        $response = $this->send($method, $url, $headers, $body);
        $status = (int) $response['status'];
        $rawBody = (string) $response['body'];
        $transportError = trim((string) ($response['error'] ?? ''));

        $data = json_decode($rawBody, true);
        $data = is_array($data) ? $data : [];

        if ($transportError !== '') {
            return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => $transportError];
        }
        if ($status < 200 || $status >= 300) {
            $error = (string) ($data['description'] ?? $data['code'] ?? $data['message'] ?? ('HTTP ' . $status));

            return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => $error];
        }

        return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => ''];
    }

    /**
     * @param list<string> $headers
     * @return array{status:int, body:string, error?:string}
     */
    private function send(string $method, string $url, array $headers, string $body): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $headers, $body);
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                return ['status' => 0, 'body' => '', 'error' => 'curl_init failed'];
            }

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => self::TIMEOUT,
                CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            ]);
            if ($body !== '') {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }

            $result = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = $result === false ? (string) curl_error($ch) : '';
            $responseBody = $result === false ? '' : (string) $result;
            curl_close($ch);

            return ['status' => $status, 'body' => $responseBody, 'error' => $error];
        }

        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $body,
                'timeout' => self::TIMEOUT,
                'ignore_errors' => true,
            ],
        ]);
        $result = @file_get_contents($url, false, $context);
        $status = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', (string) $http_response_header[0], $m) === 1) {
            $status = (int) $m[1];
        }

        return [
            'status' => $status,
            'body' => $result === false ? '' : (string) $result,
            'error' => $result === false ? 'request failed' : '',
        ];
    }
}
