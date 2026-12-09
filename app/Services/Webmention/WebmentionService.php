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
            $meta = $this->extractMeta($html, $target);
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
        $path = (string) ($parts['path'] ?? '');
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . (string) $parts['query'] : '';

        return $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($path !== '' ? $path : '/') . $query;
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

    /** Загрузить HTML страницы с таймаутом. */
    public function fetch(string $url): string
    {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 8,
                'follow_location' => 1,
                'max_redirects' => 3,
                'header' => "User-Agent: Blog-Webmention/0.1\r\nAccept: text/html\r\n",
            ],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);

        $content = @file_get_contents($url, false, $ctx);

        return is_string($content) ? mb_substr($content, 0, 300000) : '';
    }

    /** Содержит ли страница ссылку на target (без учёта якоря)? */
    private function pageLinksTo(string $html, string $target): bool
    {
        $needle = rawurldecode($target);
        if ($needle === '') {
            return false;
        }
        $stripped = preg_replace('/#.*$/', '', $needle) ?? $needle;

        return $stripped !== ''
            && (str_contains($html, $needle) || str_contains($html, $stripped));
    }

    /**
     * Извлечь тип и метаданные упоминания по microformats2.
     *
     * @return array{type:string, author_name:?string, author_url:?string, content_text:?string}
     */
    private function extractMeta(string $html, string $target): array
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
        foreach ($xp->query('//a[contains(@rel,"in-reply-to")]|//a[contains(@rel,"u-like-of")]|//a[contains(@rel,"u-repost-of")]|//a[contains(@rel,"u-bookmark-of")]|//a[contains(@rel,"u-favorite-of")]') as $a) {
            if (!$a instanceof \DOMElement) {
                continue;
            }
            $href = trim((string) $a->getAttribute('href'));
            if ($href !== '' && str_contains($target, $this->normalizeUrlOrRaw($href))) {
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

    private function firstOf(\DOMXPath $xp, string ...$queries): string
    {
        foreach ($queries as $q) {
            $node = $xp->query($q)->item(0);
            if ($node !== null) {
                return trim((string) $node->textContent);
            }
        }

        return '';
    }

    private function normalizeUrlOrRaw(string $href): string
    {
        return $this->normalizeUrl(preg_match('#^https?://#i', $href) ? $href : ('http://' . ltrim($href, '/')));
    }
}