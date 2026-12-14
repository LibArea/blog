<?php

declare(strict_types=1);

namespace App\Services\Webmention;

/**
 * Загрузка HTML источника с защитой от SSRF.
 *
 * Каждый переход (включая редиректы) проверяется: только http/https,
 * общедоступный хост, порт 80/443. TLS-сертификат проверяется.
 */
final class WebmentionFetcher
{
    /** Максимальный размер скачиваемой страницы. */
    private const MAX_BYTES = 300000;

    /** Сколько редиректов проходим (каждый проверяется на SSRF). */
    private const MAX_REDIRECTS = 3;

    /** Разрешённые порты: webmention живёт на обычном веб-порту. */
    private const ALLOWED_PORTS = [80, 443];

    /**
     * Загрузить HTML страницы с таймаутом.
     */
    public function fetch(string $url): string
    {
        $current = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if (!self::isFetchableUrl($current)) {
                return '';
            }

            [$body, $location] = $this->request($current);

            if ($location === null) {
                return $this->looksLikeHtml($body) ? $body : '';
            }

            $current = WebmentionUrl::resolve($current, $location);
        }

        return '';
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

        return self::isPublicHost($host);
    }

    /** Один HTTP-запрос без автоматических редиректов.
     *
     *  Адрес резолвится один раз, IP проверяется и «пиновается» в запросе
     *  (CURLOPT_RESOLVE): между проверкой и соединением DNS больше не участвует,
     *  поэтому DNS rebinding (TOCTOU) не проходит.
     *
     * @return array{0:string,1:?string} тело и Location (или null)
     */
    private function request(string $url): array
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return ['', null];
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);

        $ips = self::resolvePublicIps($host);
        if ($ips === null || $ips === []) {
            return ['', null];
        }

        if (function_exists('curl_init')) {
            return $this->requestPinned($url, $host, $port, $ips[0]);
        }

        // Без cURL пиннинг недоступен: поток резолвит хост сам. Хост уже проверен.
        return $this->requestStream($url);
    }

    /**
     * cURL-запрос с привязкой соединения к проверенному IP.
     *
     * @return array{0:string,1:?string}
     */
    private function requestPinned(string $url, string $host, int $port, string $ip): array
    {
        $resolve = $host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip);

        $ch = curl_init($url);
        if ($ch === false) {
            return ['', null];
        }

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RESOLVE => [$resolve],
            CURLOPT_HTTPHEADER => [
                'User-Agent: Blog-Webmention/0.1',
                'Accept: text/html,application/xhtml+xml',
            ],
        ];

        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'http,https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        curl_setopt_array($ch, $options);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $location = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);

        if (!is_string($body)) {
            return ['', null];
        }

        if ($status >= 300 && $status < 400 && is_string($location) && $location !== '') {
            return ['', $location];
        }

        // 4xx/5xx — источник недостоверен.
        if ($status >= 400) {
            return ['', null];
        }

        return [substr($body, 0, self::MAX_BYTES), null];
    }

    /**
     * Запасной путь без cURL. Хост уже проверен вызывающим кодом.
     *
     * @return array{0:string,1:?string}
     */
    private function requestStream(string $url): array
    {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 8,
                'follow_location' => 0,
                'max_redirects' => 0,
                'ignore_errors' => true,
                'header' => "User-Agent: Blog-Webmention/0.1\r\nAccept: text/html,application/xhtml+xml\r\n",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $handle = @fopen($url, 'rb', false, $ctx);
        if ($handle === false) {
            return ['', null];
        }

        $body = (string) stream_get_contents($handle, self::MAX_BYTES);
        $headers = $http_response_header;
        fclose($handle);

        $status = 0;
        $location = null;

        foreach ($headers as $index => $line) {
            if ($index === 0 && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
                continue;
            }
            if (stripos($line, 'Location:') === 0) {
                $location = trim(substr($line, 9));
            }
        }

        if ($status >= 300 && $status < 400 && $location !== null && $location !== '') {
            return ['', $location];
        }

        // 4xx/5xx — источник недостоверен.
        if ($status >= 400) {
            return ['', null];
        }

        return [$body, null];
    }

    /** Похоже ли на HTML (обрезаем бинарные ответы и JSON). */
    private function looksLikeHtml(string $body): bool
    {
        $head = strtolower(substr($body, 0, 1024));

        return $body !== ''
            && !str_starts_with($head, '{"')
            && !str_contains($head, "\x00");
    }

    private static function isPublicHost(string $host): bool
    {
        return self::resolvePublicIps($host) !== null;
    }

    /**
     * Резолв хоста в IP (IPv4 и IPv6) с проверкой, что все адреса публичные.
     *
     * Возвращает проверенные IP для «пиннинга» в запросе; null — если хост
     * не резолвится или хотя бы один адрес приватный/локальный.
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
