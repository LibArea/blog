<?php

declare(strict_types=1);

namespace App\Services\Webmention;

use App\Models\PostQuery;
use App\Models\Settings;
use App\Models\Webmention;
use App\Services\Http\Url;
use App\Services\Security\Throttle;

/**
 * Обработка входящих Webmention.
 *
 * Проверяет, что target — это опубликованный пост блога, источник корректен
 * (в нём действительно есть ссылка на target), применяет анти-спам (троттлинг
 * и, при необходимости, проверку достоверности) и сохраняет упоминание.
 */
final class WebmentionService
{
    /** Ответ по протоколу: 202 — принято, 400 — невалидно, 429 — превышен лимит. */
    public const ACCEPTED = 202;
    public const BAD_REQUEST = 400;
    public const RATE_LIMITED = 429;

    /**
     * @return array{status:int, error:?string, updated?:bool, moderated?:bool}
     */
    public function handle(string $source, string $target, string $ip = ''): array
    {
        // 1. Приём выключен.
        if (!Settings::flag('webmention.enabled')) {
            return ['status' => 400, 'error' => 'webmention.disabled'];
        }

        $source = $this->normalizeUrl($source);
        $target = $this->normalizeUrl($target);

        if ($source === '' || $target === '') {
            return ['status' => 400, 'error' => 'webmention.invalid_url'];
        }

        if ($source === $target) {
            return ['status' => 400, 'error' => 'webmention.same_url'];
        }

        // 2. target должен быть нашим опубликованным постом.
        $post = $this->resolveTarget($target);
        if ($post === null) {
            return ['status' => 400, 'error' => 'webmention.bad_target'];
        }

        // 3. Анти-спам: лимит приёма с IP.
        $ip = $ip !== '' ? $ip : Throttle::ip();
        $rateCount = Settings::number('webmention.rate_count', 1, 200);
        $rateWindow = Settings::number('webmention.rate_window', 60, 86400);
        if (!Throttle::attempt('webmention:' . $ip, $rateCount, $rateWindow)) {
            return ['status' => self::RATE_LIMITED, 'error' => 'webmention.rate_limited'];
        }

        // 4. Дубликат — уже принимали.
        if (Webmention::exists($source, $target)) {
            return ['status' => self::ACCEPTED, 'error' => null, 'updated' => true];
        }

        // 5. Проверка достоверности источника (опционально, формат microformats2).
        $meta = ['type' => 'mention', 'author_name' => null, 'author_url' => null, 'content_text' => null];

        if (Settings::flag('webmention.verify_source')) {
            $html = $this->fetch($source);
            if ($html === '') {
                return ['status' => 400, 'error' => 'webmention.unreachable_source'];
            }
            if (!$this->pageLinksTo($html, $target)) {
                return ['status' => 400, 'error' => 'webmention.no_link'];
            }
            $meta = $this->extractMeta($html, $source, $target);
        }

        // 6. Модерация: вкл — pending, выкл — сразу approved.
        $status = Settings::flag('webmention.moderation') ? Webmention::STATUS_PENDING : Webmention::STATUS_APPROVED;

        Webmention::create([
            'post_id' => (int) $post['id'],
            'source' => $source,
            'target' => $target,
            'type' => $meta['type'],
            'author_name' => $meta['author_name'],
            'author_url' => $meta['author_url'],
            'content_text' => $meta['content_text'],
            'status' => $status,
            'ip_address' => $ip,
        ]);

        // Уведомления на сайте: агрегат для модерации или сообщение автору.
        $notify = new \App\Services\Notifications\Notify();
        if ($status === Webmention::STATUS_PENDING) {
            $notify->webmentionPending((string) ($post['title'] ?? ''));
        } else {
            $notify->webmentionReceived($post, $source, $meta['author_name'], $meta['type']);
        }

        return ['status' => self::ACCEPTED, 'error' => null, 'moderated' => $status === Webmention::STATUS_PENDING];
    }

    /** Привести URL к каноническому виду (http/https, без якоря). */
    public function normalizeUrl(string $url): string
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

    /** Найти опубликованный пост по URL target.
     *
     * @return array<string, mixed>|null
     */
    private function resolveTarget(string $target): ?array
    {
        $path = (string) parse_url($target, PHP_URL_PATH);
        $slug = trim($path, '/');

        if ($slug === '') {
            return null;
        }
        // Якоря/параметры игнорируем; слаг — единственный сегмент (посты в корне).
        $slug = (string) explode('/', $slug)[0];

        return PostQuery::findBySlug($slug);
    }

    /** Максимальный размер скачиваемой страницы. */
    private const MAX_BYTES = 300000;

    /** Сколько редиректов проходим (каждый проверяется на SSRF). */
    private const MAX_REDIRECTS = 3;

    /** Разрешённые порты: webmention живёт на обычном веб-порту. */
    private const ALLOWED_PORTS = [80, 443];

    /**
     * Загрузить HTML страницы с таймаутом.
     *
     * Каждый переход (включая редиректы) проверяется на SSRF: только
     * http/https, общедоступный хост, порт 80/443. TLS-сертификат проверяется.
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

            $current = $this->resolveAgainst($current, $location);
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

    /** Привести абсолютный адрес к нормальному виду относительно базового. */
    private function resolveAgainst(string $base, string $url): string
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

    /** Содержит ли страница ссылку на target (без учёта якоря)? */
    private function pageLinksTo(string $html, string $target): bool
    {
        $needle = rawurldecode($target);
        if ($needle === '') {
            return false;
        }
        $stripped = (string) preg_replace('/#.*$/', '', $needle);
        $path = (string) parse_url($stripped, PHP_URL_PATH);

        foreach (array_unique([$needle, $stripped, $path, htmlspecialchars($stripped, ENT_QUOTES)]) as $candidate) {
            if ($candidate !== '' && str_contains($html, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Извлечь тип и метаданные упоминания по microformats2.
     *
     * @return array{type:string, author_name:?string, author_url:?string, content_text:?string}
     */
    private function extractMeta(string $html, string $source, string $target): array
    {
        if (!class_exists(\DOMDocument::class)) {
            return ['type' => 'mention', 'author_name' => null, 'author_url' => null, 'content_text' => null];
        }

        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $type = 'mention';
        $xp = new \DOMXPath($doc);

        // rel-* ссылки указывают на тип взаимодействия.
        $relLinks = $xp->query('//a[contains(@rel,"in-reply-to")]|//a[contains(@rel,"u-like-of")]|//a[contains(@rel,"u-repost-of")]|//a[contains(@rel,"u-bookmark-of")]|//a[contains(@rel,"u-favorite-of")]');

        foreach ($relLinks === false ? [] : $relLinks as $a) {
            if (!$a instanceof \DOMElement) {
                continue;
            }
            $href = trim((string) $a->getAttribute('href'));
            if ($href === '' || !$this->hrefTargets($href, $source, $target)) {
                continue;
            }
            $rel = (string) $a->getAttribute('rel');
            $type = match (true) {
                str_contains($rel, 'in-reply-to') => 'reply',
                str_contains($rel, 'u-like-of') => 'like',
                str_contains($rel, 'u-repost-of') => 'repost',
                str_contains($rel, 'u-bookmark-of') => 'bookmark',
                default => 'mention',
            };
            break;
        }

        $authorName = $this->firstOf($xp, '//*[contains(@class,"p-name")][1]', '//h1[1]', '//h2[1]');
        $authorUrl = $this->firstOf($xp, '//a[contains(@class,"u-url")][1]');
        $content = $this->firstOf($xp, '//*[contains(@class,"e-content")][1]', '//article[1]', '//p[1]');

        $authorName = $authorName !== '' ? mb_substr(trim($authorName), 0, 150) : null;
        $authorUrl = $authorUrl !== '' ? mb_substr(trim($authorUrl), 0, 500) : null;
        $content = $content !== '' ? mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags($content)) ?? ''), 0, 1000) : null;

        return [
            'type' => $type,
            'author_name' => $authorName,
            'author_url' => $authorUrl,
            'content_text' => $content,
        ];
    }

    /** Ведёт ли href (абсолютный или относительный к source) на target. */
    private function hrefTargets(string $href, string $source, string $target): bool
    {
        $absolute = $this->normalizeUrl($this->resolveAgainst($source, $href));
        $wanted = $this->normalizeUrl($target);

        if ($absolute === '' || $wanted === '') {
            return false;
        }

        $a = (array) parse_url($absolute);
        $b = (array) parse_url($wanted);

        if (strcasecmp((string) ($a['host'] ?? ''), (string) ($b['host'] ?? '')) !== 0) {
            return false;
        }

        $pathA = rtrim((string) ($a['path'] ?? '/'), '/');
        $pathB = rtrim((string) ($b['path'] ?? '/'), '/');

        return ($pathA === '' ? '/' : $pathA) === ($pathB === '' ? '/' : $pathB);
    }

    private function firstOf(\DOMXPath $xp, string ...$queries): string
    {
        foreach ($queries as $q) {
            $nodes = $xp->query($q);
            $node = $nodes === false ? null : $nodes->item(0);
            if ($node !== null) {
                return trim((string) $node->textContent);
            }
        }

        return '';
    }
}
