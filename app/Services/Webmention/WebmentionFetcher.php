<?php

declare(strict_types=1);

namespace App\Services\Webmention;

/**
 * Загрузка HTML источника входящего Webmention.
 *
 * Каждый переход (включая редиректы) проверяется на SSRF через
 * WebmentionHttpClient: только http/https, публичный IP, порт 80/443.
 */
final class WebmentionFetcher
{
    /** Сколько редиректов проходим (каждый проверяется на SSRF). */
    private const MAX_REDIRECTS = 3;

    private readonly WebmentionHttpClient $client;

    public function __construct(?WebmentionHttpClient $client = null)
    {
        $this->client = $client ?? new WebmentionHttpClient();
    }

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

            $response = $this->client->request('GET', $current);

            if ($response['status'] === 0) {
                return '';
            }

            if ($response['status'] >= 300 && $response['status'] < 400
                && $response['location'] !== null && $response['location'] !== ''
            ) {
                $current = WebmentionUrl::resolve($current, $response['location']);

                continue;
            }

            // 4xx/5xx — источник недостоверен.
            if ($response['status'] >= 400) {
                return '';
            }

            return $this->looksLikeHtml($response['body']) ? $response['body'] : '';
        }

        return '';
    }

    /**
     * Можно ли безопасно запрашивать этот адрес (защита от SSRF).
     */
    public static function isFetchableUrl(string $url): bool
    {
        return WebmentionHttpClient::isFetchableUrl($url);
    }

    /** Похоже ли на HTML (обрезаем бинарные ответы и JSON). */
    private function looksLikeHtml(string $body): bool
    {
        $head = strtolower(substr($body, 0, 1024));

        return $body !== ''
            && !str_starts_with($head, '{"')
            && !str_contains($head, "\x00");
    }
}
