<?php

declare(strict_types=1);

namespace App\Services\Webmention;

use App\Models\Settings;
use App\Models\Webmention;
use App\Models\PostContent;
use App\Services\Http\Url;

/**
 * Исходящие Webmention: при публикации поста находим все внешние ссылки
 * в контенте, для каждой пробуем обнаружить эндпоинт приёма и добавляем
 * в очередь (webmentions_outbox), которую потом разбирает крон.
 */
final class WebmentionOutgoingService
{
    /** Разбирать очередь (вызывается из крона/обслуживания).
     *
     * @return array{sent:int, errors:int}
     */
    public function dispatchPending(int $limit = 10): array
    {
        $sent = 0;
        $errors = 0;

        foreach (Webmention::outgoingPending($limit) as $row) {
            $ok = $this->send((int) $row['id'], (string) $row['endpoint'], (string) $row['source'], (string) $row['target']);
            $ok ? $sent++ : $errors++;
        }

        return ['sent' => $sent, 'errors' => $errors];
    }

    /** Собрать очередь при публикации поста. Возвращает число новых задач.
     *
     * @param array<string, mixed> $post
     */
    public function enqueueForPost(array $post): int
    {
        if (!Settings::flag('webmention.outgoing') || !Settings::flag('webmention.enabled')) {
            return 0;
        }
        if ((string) ($post['status'] ?? '') !== 'published') {
            return 0;
        }

        $source = Url::absolute('/' . ltrim((string) ($post['slug'] ?? ''), '/'));
        $html = PostContent::contentHtml($post);
        $targets = $this->externalLinks($html, $source);

        $queued = 0;
        foreach ($targets as $target) {
            $endpoint = $this->discoverEndpoint($target);
            if ($endpoint === null) {
                continue;
            }
            Webmention::enqueueOutgoing($source, $target, $endpoint);
            $queued++;
        }

        return $queued;
    }

    /** Внешние ссылки из HTML (не наш хост, http/https).
     *
     * @return array<int, string>
     */
    private function externalLinks(string $html, string $ownUrl): array
    {
        if ($html === '' || preg_match_all('/<a\s[^>]*href=["\']([^"\']+)["\']/i', $html, $m, PREG_SET_ORDER) === false) {
            return [];
        }

        $ownHost = (string) parse_url($ownUrl, PHP_URL_HOST) ?: '';
        $seen = [];
        foreach ($m as $tuple) {
            $href = trim((string) $tuple[1]);
            if ($href === '' || !preg_match('#^https?://#i', $href)) {
                continue;
            }
            $host = (string) parse_url($href, PHP_URL_HOST);
            if ($host === '' || ($ownHost !== '' && strtolower($host) === strtolower($ownHost))) {
                continue;
            }
            // Без якоря.
            $href = preg_replace('/#.*$/', '', $href) ?? $href;
            if (!isset($seen[$href])) {
                $seen[$href] = true;
            }
        }

        return array_keys($seen);
    }

    /** Обнаружить эндпоинт Webmention на странице-цели (rel=webmention). */
    private function discoverEndpoint(string $target): ?string
    {
        $html = (new \App\Services\Webmention\WebmentionService())->fetch($target);
        if ($html === '') {
            return null;
        }

        // <link rel="webmention" href="..."> или <a rel="webmention" href="...">.
        if (preg_match('/<link[^>]+rel=["\'][^"\']*\bwebmention\b[^"\']*["\'][^>]*>/i', $html, $l)) {
            if (preg_match('/href=["\']([^"\']+)["\']/i', $l[0], $h)) {
                return $this->resolveUrl($target, $h[1]);
            }
        }
        if (preg_match('/<a[^>]+rel=["\'][^"\']*\bwebmention\b[^"\']*["\'][^>]*>/i', $html, $a)) {
            if (preg_match('/href=["\']([^"\']+)["\']/i', $a[0], $h)) {
                return $this->resolveUrl($target, $h[1]);
            }
        }

        return null;
    }

    private function resolveUrl(string $base, string $url): string
    {
        $url = trim($url);
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        if (str_starts_with($url, '//')) {
            $scheme = (string) parse_url($base, PHP_URL_SCHEME);
            return $scheme . ':' . $url;
        }
        if (str_starts_with($url, '/')) {
            $parts = (array) parse_url($base);
            return (($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? '')) . $url;
        }

        // Относительный путь — присоединяем к каталогу.
        $baseUrl = (string) preg_replace('#/[^/]*$#', '/', $base);

        return $baseUrl . $url;
    }

    /** Отправить одно исходящее уведомление. */
    private function send(int $id, string $endpoint, string $source, string $target): bool
    {
        try {
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'timeout' => 10,
                    'follow_location' => 0,
                    'header' => "Content-Type: application/x-www-form-urlencoded\r\nUser-Agent: Blog-Webmention/0.1\r\n",
                    'content' => http_build_query(['source' => $source, 'target' => $target]),
                    'ignore_errors' => true,
                ],
                'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
            ]);

            $resp = @file_get_contents($endpoint, false, $ctx);
            $ok = $resp !== false;

            Webmention::markOutgoingSent($id, $ok, $ok ? '' : 'connection failed');
        } catch (\Throwable $e) {
            Webmention::markOutgoingSent($id, false, $e->getMessage());

            return false;
        }

        return true;
    }
}