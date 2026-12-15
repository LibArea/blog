<?php

declare(strict_types=1);

namespace App\Services\Webmention;

/**
 * HTTP-клиент для Webmention.
 *
 * Подключается только к проверенному публичному IP (DNS-пиннинг):
 * в cURL через CURLOPT_RESOLVE, без cURL — через потоковый сокет к IP
 * с проверкой TLS-сертификата по имени хоста. Размер ответа ограничивается
 * во время чтения, редиректы обрабатывает вызывающий код.
 */
final class WebmentionHttpClient
{
    /** Максимальный размер ответа по умолчанию. */
    public const MAX_BYTES = 300000;

    /** Разрешённые порты: webmention живёт на обычном веб-порту. */
    private const ALLOWED_PORTS = [80, 443];

    private const TIMEOUT = 8;

    /**
     * Один запрос без редиректов.
     *
     * @param array<int, string> $headers
     * @return array{status:int, body:string, location:?string}
     */
    public function request(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        int $maxBytes = self::MAX_BYTES
    ): array {
        if (!self::isFetchableUrl($url)) {
            return ['status' => 0, 'body' => '', 'location' => null];
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return ['status' => 0, 'body' => '', 'location' => null];
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);

        $ips = self::resolvePublicIps($host);
        if ($ips === null || $ips === []) {
            return ['status' => 0, 'body' => '', 'location' => null];
        }

        if (function_exists('curl_init')) {
            return $this->requestCurl($method, $url, $headers, $body, $maxBytes, $host, $port, $ips[0]);
        }

        return $this->requestSocket($method, $url, $headers, $body, $maxBytes, $host, $port, $ips[0]);
    }

    /**
     * Можно ли безопасно запрашивать этот адрес (защита от SSRF).
     */
    public static function isFetchableUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $host = (string) ($parts['host'] ?? '');
        if ($host === '') {
            return false;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if (!in_array($port, self::ALLOWED_PORTS, true)) {
            return false;
        }

        return self::resolvePublicIps($host) !== null;
    }

    /**
     * cURL с привязкой соединения к проверенному IP. Лимит размера действует
     * во время чтения: лишние байты не попадают в память.
     *
     * @param array<int, string> $headers
     * @return array{status:int, body:string, location:?string}
     */
    private function requestCurl(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $maxBytes,
        string $host,
        int $port,
        string $ip
    ): array {
        $resolve = $host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip);

        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'location' => null];
        }

        $buffer = '';
        $limit = max(1, $maxBytes);

        $options = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RESOLVE => [$resolve],
            CURLOPT_HTTPHEADER => array_merge([
                'User-Agent: Blog-Webmention/0.1',
                'Accept: text/html,application/xhtml+xml',
            ], $headers),
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$buffer, $limit): int {
                $remain = $limit - strlen($buffer);
                if ($remain <= 0) {
                    return 0;
                }
                if (strlen($chunk) > $remain) {
                    $buffer .= substr($chunk, 0, $remain);

                    return 0;
                }
                $buffer .= $chunk;

                return strlen($chunk);
            },
        ];

        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body ?? '';
        } elseif ($method !== 'GET') {
            $options[CURLOPT_CUSTOMREQUEST] = $method;
        }

        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'http,https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        curl_setopt_array($ch, $options);

        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $location = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);

        return [
            'status' => $status,
            'body' => $buffer,
            'location' => is_string($location) && $location !== '' ? $location : null,
        ];
    }

    /**
     * Запасной путь без cURL: соединение с проверенным IP, TLS с SNI
     * (сертификат проверяется по имени хоста), ручной HTTP/1.1.
     *
     * @param array<int, string> $headers
     * @return array{status:int, body:string, location:?string}
     */
    private function requestSocket(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $maxBytes,
        string $host,
        int $port,
        string $ip
    ): array {
        $parts = (array) parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? 'http'));
        $path = (string) ($parts['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        if (isset($parts['query']) && $parts['query'] !== '') {
            $path .= '?' . $parts['query'];
        }

        $remote = ($scheme === 'https' ? 'tls' : 'tcp') . '://'
            . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':' . $port;

        $context = stream_context_create([
            'ssl' => [
                'peer_name' => $host,
                'SNI_enabled' => true,
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $socket = @stream_socket_client($remote, $errno, $errstr, self::TIMEOUT, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            return ['status' => 0, 'body' => '', 'location' => null];
        }

        stream_set_timeout($socket, self::TIMEOUT);

        $hostHeader = $host . ((($scheme === 'https' && $port !== 443) || ($scheme === 'http' && $port !== 80)) ? ':' . $port : '');
        $request = $method . ' ' . $path . " HTTP/1.1\r\n"
            . 'Host: ' . $hostHeader . "\r\n"
            . "Connection: close\r\n";

        foreach ($headers as $header) {
            $request .= $header . "\r\n";
        }

        $payload = $body ?? '';
        if ($method === 'POST' || $payload !== '') {
            $request .= 'Content-Length: ' . strlen($payload) . "\r\n";
        }

        $request .= "\r\n" . $payload;

        if (@fwrite($socket, $request) === false) {
            fclose($socket);

            return ['status' => 0, 'body' => '', 'location' => null];
        }

        $statusLine = '';
        $headersRaw = [];
        while (($line = fgets($socket, 4096)) !== false) {
            $trimmed = rtrim($line, "\r\n");
            if ($trimmed === '') {
                break;
            }
            if ($statusLine === '') {
                $statusLine = $trimmed;
                continue;
            }
            $headersRaw[] = $trimmed;
        }

        $status = 0;
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $statusLine, $match) === 1) {
            $status = (int) $match[1];
        }

        $location = null;
        foreach ($headersRaw as $line) {
            if (stripos($line, 'Location:') === 0) {
                $location = trim(substr($line, 9));
                break;
            }
        }

        $bodyText = '';
        $limit = max(1, $maxBytes);
        while (!feof($socket) && strlen($bodyText) < $limit) {
            $chunk = fread($socket, min(8192, max(1, $limit - strlen($bodyText))));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $bodyText .= $chunk;
        }
        fclose($socket);

        return ['status' => $status, 'body' => $bodyText, 'location' => $location];
    }

    /**
     * Резолв хоста в IP (IPv4 и IPv6) с проверкой, что все адреса публичные.
     *
     * Непубличные адреса и локальные имена сразу отсекаются: запрос к ним
     * не уйдёт даже при ошибке в проверке вызывающего кода.
     *
     * @return list<string>|null
     */
    private static function resolvePublicIps(string $host): ?array
    {
        $host = strtolower(trim($host, '[]'));

        if ($host === ''
            || $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || str_ends_with($host, '.home.arpa')
        ) {
            return null;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicIp($host) ? [$host] : null;
        }

        $ips = [];

        // A и AAAA: gethostbynamel отдаёт только IPv4, поэтому dns_get_record.
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip) && $ip !== '') {
                    $ips[] = $ip;
                }
            }
        }

        if ($ips === []) {
            $resolved = @gethostbynamel($host);
            if (is_array($resolved)) {
                $ips = $resolved;
            }
        }

        $ips = array_values(array_unique($ips));
        if ($ips === []) {
            return null;
        }

        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return null;
            }
        }

        return $ips;
    }

    private static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        if (str_contains($ip, ':')) {
            $lower = strtolower($ip);

            return !str_starts_with($lower, 'fc') && !str_starts_with($lower, 'fd') && !str_starts_with($lower, 'fe80');
        }

        $long = ip2long($ip);
        if ($long === false) {
            return false;
        }

        // Carrier-grade NAT 100.64.0.0/10.
        return !($long >= ip2long('100.64.0.0') && $long <= ip2long('100.127.255.255'));
    }
}
