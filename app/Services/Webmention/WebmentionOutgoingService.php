<?php

declare(strict_types=1);

namespace App\Services\Webmention;

use App\Models\EntryQuery;
use App\Models\Webmention;
use App\Services\EditorJsRenderer;
use App\Services\Http\Url;
use App\Services\Settings\TypedSettings;

/**
 * Исходящие Webmention: при публикации поста находим все внешние ссылки
 * в контенте, для каждой пробуем обнаружить эндпоинт приёма и добавляем
 * в очередь (webmentions_outbox), которую потом разбирает крон.
 */
final class WebmentionOutgoingService
{
    public function __construct(
        private readonly Webmention $webmention,
        private readonly EntryQuery $entryQuery,
        private readonly WebmentionFetcher $fetcher,
        private readonly EditorJsRenderer $renderer,
        private readonly TypedSettings $settings,
    ) {
    }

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

        foreach ($this->webmention->outgoingPending($limit) as $row) {
            if ($timeBudgetSeconds > 0 && (microtime(true) - $started) >= $timeBudgetSeconds) {
                break;
            }

            $id = (int) $row['id'];

            // Аренда: если задачу уже забрал другой обработчик, пропускаем.
            if (!$this->webmention->lockOutgoing($id)) {
                continue;
            }

            $source = (string) $row['source'];
            $target = (string) $row['target'];

            // Запись могли снять с публикации или перенести дату — такую
            // задачу не отправляем.
            if (!$this->sourceIsPublished($source, (int) ($row['entry_id'] ?? 0))) {
                $this->webmention->cancelOutgoing($id);
                continue;
            }
            $endpoint = (string) ($row['endpoint'] ?? '');

            if ($endpoint === '') {
                $endpoint = (string) ($this->discoverEndpoint($target) ?? '');
                if ($endpoint === '') {
                    $this->webmention->markOutgoingSent($id, false, 'webmention endpoint not found');
                    $errors++;
                    continue;
                }
                $this->webmention->setOutgoingEndpoint($id, $endpoint);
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
        if (!$this->settings->flag('webmention.outgoing') || !$this->settings->flag('webmention.enabled')) {
            return 0;
        }
        if ((string) ($post['status'] ?? '') !== 'published') {
            return 0;
        }

        // Отложенная публикация ещё не видна читателям — уведомлять о ней рано.
        $publishedAt = trim((string) ($post['published_at'] ?? ''));
        if ($publishedAt !== '') {
            $timestamp = strtotime($publishedAt);
            if ($timestamp !== false && $timestamp > time()) {
                return 0;
            }
        }

        $slug = trim((string) ($post['slug'] ?? ''));
        if ($slug === '') {
            return 0;
        }
        $locale = isset($post['locale']) && (string) $post['locale'] !== '' ? (string) $post['locale'] : null;
        $source = Url::absolute(\App\Services\Content\EntryTypes::url('post', $slug, $locale));
        $raw = $post['content_json'] ?? '';
        $html = is_string($raw) && trim($raw) !== '' && str_starts_with(ltrim($raw), '{')
            ? $this->renderer->render($raw)
            : '';
        $targets = $this->externalLinks($html, $source);
        $entryId = (int) ($post['id'] ?? 0);

        foreach ($targets as $target) {
            $this->webmention->enqueueOutgoing($source, $target, null, $entryId > 0 ? $entryId : null);
        }

        return count($targets);
    }

    /** Опубликована ли именно та версия записи, которой принадлежит адрес source. */
    private function sourceIsPublished(string $source, int $entryId = 0): bool
    {
        $rawPath = '/' . trim((string) parse_url($source, PHP_URL_PATH), '/');
        $parsed = \App\Services\I18n\ContentLocale::parsePath($rawPath);
        $path = trim($parsed['path'], '/');
        if ($path === '') {
            return false;
        }

        // /{slug} — обычный пост; /{type}/{slug} — запись другого типа.
        $parts = explode('/', $path);
        $slug = (string) end($parts);
        $type = count($parts) === 2 ? (string) $parts[0] : 'post';
        if (count($parts) > 2) {
            return false;
        }

        $entryQuery = $this->entryQuery;
        if ($entryId > 0) {
            $row = $entryQuery->findPublishedAnyVisibilityById($entryId, $type);
            if ($row === null) {
                return false;
            }
            if ((string) ($row['slug'] ?? '') !== $slug) {
                return false;
            }
            $expectedLocale = $parsed['locale'] ?? null;
            if ($expectedLocale !== null) {
                return (string) ($row['locale'] ?? '0') === $expectedLocale;
            }

            return true;
        }

        if ($type === 'post') {
            return $entryQuery->findPublishedByType('post', $slug) !== null;
        }

        return $entryQuery->findPublishedByType($type, $slug) !== null;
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
        $html = $this->fetcher->fetch($target);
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
            $this->webmention->markOutgoingSent($id, false, 'endpoint is not a public http(s) url');

            return false;
        }

        try {
            // Тот же клиент, что у входящих: проверенный IP и лимит ответа.
            $response = (new WebmentionHttpClient())->request(
                'POST',
                $endpoint,
                ['Content-Type: application/x-www-form-urlencoded'],
                http_build_query(['source' => $source, 'target' => $target]),
                4096
            );

            $status = $response['status'];
            $ok = in_array($status, [200, 201, 202], true);
            $this->webmention->markOutgoingSent($id, $ok, $ok ? '' : ($status === 0 ? 'connection failed' : 'HTTP ' . $status));

            return $ok;
        } catch (\Throwable $e) {
            $this->webmention->markOutgoingSent($id, false, $e->getMessage());

            return false;
        }
    }
}
