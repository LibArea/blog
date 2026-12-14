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
     * Для задач без найденного эндпоинта сначала выполняется обнаружение —
     * сеть трогается только здесь, а не при сохранении поста.
     *
     * @param int $timeBudgetSeconds остановиться, если работа заняла больше
     *                               (0 — без ограничения, режим крона)
     * @return array{sent:int, errors:int}
     */
    public function dispatchPending(int $limit = 10, int $timeBudgetSeconds = 0): array
    {
        $sent = 0;
        $errors = 0;
        $started = microtime(true);

        foreach (Webmention::outgoingPending($limit) as $row) {
            if ($timeBudgetSeconds > 0 && (microtime(true) - $started) >= $timeBudgetSeconds) {
                break;
            }

            $id = (int) $row['id'];

            // Аренда: если задачу уже забрал другой обработчик, пропускаем.
            if (!Webmention::lockOutgoing($id)) {
                continue;
            }

            $source = (string) $row['source'];
            $target = (string) $row['target'];
            $endpoint = (string) ($row['endpoint'] ?? '');

            if ($endpoint === '') {
                $endpoint = (string) ($this->discoverEndpoint($target) ?? '');
                if ($endpoint === '') {
                    Webmention::markOutgoingSent($id, false, 'webmention endpoint not found');
                    $errors++;
                    continue;
                }
                Webmention::setOutgoingEndpoint($id, $endpoint);
            }

            $ok = $this->send($id, $endpoint, $source, $target);
            $ok ? $sent++ : $errors++;
        }

        return ['sent' => $sent, 'errors' => $errors];
    }

    /** Собрать очередь при публикации поста. Возвращает число новых задач.
     *
     * Сетевых запросов здесь нет: эндпоинты обнаруживаются при разборе
     * очереди, иначе сохранение поста зависело бы от чужих сайтов.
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

        foreach ($targets as $target) {
            Webmention::enqueueOutgoing($source, $target, null);
        }

        return count($targets);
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
        $html = (new WebmentionService())->fetch($target);
        if ($html === '') {
            return null;
        }

        // <link rel="webmention" href="..."> или <a rel="webmention" href="...">.
        if (preg_match('/<link[^>]+rel=["\'][^"\']*\bwebmention\b[^"\']*["\'][^>]*>/i', $html, $l)) {
            if (preg_match('/href=["\']([^"\']+)["\']/i', $l[0], $h)) {
                $endpoint = $this->resolveUrl($target, $h[1]);

                return WebmentionService::isFetchableUrl($endpoint) ? $endpoint : null;
            }
        }
        if (preg_match('/<a[^>]+rel=["\'][^"\']*\bwebmention\b[^"\']*["\'][^>]*>/i', $html, $a)) {
            if (preg_match('/href=["\']([^"\']+)["\']/i', $a[0], $h)) {
                $endpoint = $this->resolveUrl($target, $h[1]);

                return WebmentionService::isFetchableUrl($endpoint) ? $endpoint : null;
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

    /** Отправить одно исходящее уведомление.
     *
     * Успех по протоколу — 200/201/202; защита от SSRF та же, что при приёме.
     */
    private function send(int $id, string $endpoint, string $source, string $target): bool
    {
        if (!WebmentionService::isFetchableUrl($endpoint)) {
            Webmention::markOutgoingSent($id, false, 'endpoint is not a public http(s) url');

            return false;
        }

        try {
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'timeout' => 10,
                    'follow_location' => 0,
                    'max_redirects' => 0,
                    'header' => "Content-Type: application/x-www-form-urlencoded\r\nUser-Agent: Blog-Webmention/0.1\r\n",
                    'content' => http_build_query(['source' => $source, 'target' => $target]),
                    'ignore_errors' => true,
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);

            $handle = @fopen($endpoint, 'rb', false, $ctx);
            if ($handle === false) {
                Webmention::markOutgoingSent($id, false, 'connection failed');

                return false;
            }
            stream_get_contents($handle, 4096);
            fclose($handle);

            $status = 0;
            $first = (string) ($http_response_header[0] ?? '');
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $first, $m) === 1) {
                $status = (int) $m[1];
            }

            $ok = in_array($status, [200, 201, 202], true);
            Webmention::markOutgoingSent($id, $ok, $ok ? '' : 'HTTP ' . $status);

            return $ok;
        } catch (\Throwable $e) {
            Webmention::markOutgoingSent($id, false, $e->getMessage());

            return false;
        }
    }
}
