<?php

declare(strict_types=1);

namespace App\Services\Webmention;

use App\Models\Webmention;
use App\Services\Security\Throttle;

/**
 * Обработка входящих Webmention.
 *
 * Проверяет, что target — это опубликованный пост блога, источник корректен
 * (в нём действительно есть ссылка на target), применяет анти-спам (троттлинг
 * и, при необходимости, проверку достоверности) и сохраняет упоминание.
 *
 * Загрузка — WebmentionFetcher, разбор HTML — WebmentionParser,
 * нормализация адресов — WebmentionUrl.
 */
final class WebmentionService
{
    /** Ответ по протоколу: 202 — принято, 400 — невалидно, 429 — превышен лимит. */
    public const ACCEPTED = 202;
    public const BAD_REQUEST = 400;
    public const RATE_LIMITED = 429;

    private readonly WebmentionFetcher $fetcher;

    private readonly WebmentionParser $parser;

    public function __construct(?WebmentionFetcher $fetcher = null, ?WebmentionParser $parser = null)
    {
        $this->fetcher = $fetcher ?? new WebmentionFetcher();
        $this->parser = $parser ?? new WebmentionParser();
    }

    /**
     * @return array{status:int, error:?string, updated?:bool, moderated?:bool}
     */
    public function handle(string $source, string $target, string $ip = ''): array
    {
        // 1. Приём выключен.
        if (!\App\Repositories\SettingsLocator::get()->flag('webmention.enabled')) {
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
        $rateCount = \App\Repositories\SettingsLocator::get()->number('webmention.rate_count', 1, 200);
        $rateWindow = \App\Repositories\SettingsLocator::get()->number('webmention.rate_window', 60, 86400);
        if (!Throttle::attempt('webmention:' . $ip, $rateCount, $rateWindow)) {
            return ['status' => self::RATE_LIMITED, 'error' => 'webmention.rate_limited'];
        }

        // 4. Дубликат — уже принимали.
        if (\App\Bootstrap\BaseContainer::instance()->webmention()->exists($source, $target)) {
            return ['status' => self::ACCEPTED, 'error' => null, 'updated' => true];
        }

        // 5. Проверка достоверности источника (опционально, формат microformats2).
        $meta = ['type' => 'mention', 'author_name' => null, 'author_url' => null, 'content_text' => null];

        if (\App\Repositories\SettingsLocator::get()->flag('webmention.verify_source')) {
            $html = $this->fetch($source);
            if ($html === '') {
                return ['status' => 400, 'error' => 'webmention.unreachable_source'];
            }
            if (!$this->parser->pageLinksTo($html, $target)) {
                return ['status' => 400, 'error' => 'webmention.no_link'];
            }
            $meta = $this->parser->extractMeta($html, $source, $target);
        }

        // 6. Модерация: вкл — pending, выкл — сразу approved.
        $status = \App\Repositories\SettingsLocator::get()->flag('webmention.moderation') ? Webmention::STATUS_PENDING : Webmention::STATUS_APPROVED;

        \App\Bootstrap\BaseContainer::instance()->webmention()->create([
            'entry_id' => (int) $post['id'],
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
        return WebmentionUrl::normalize($url);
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

        return \App\Bootstrap\BaseContainer::instance()->entryQuery()->findBySlug($slug);
    }

    /** Загрузить HTML страницы с таймаутом. */
    public function fetch(string $url): string
    {
        return $this->fetcher->fetch($url);
    }

    /**
     * Можно ли безопасно запрашивать этот адрес (защита от SSRF).
     */
    public static function isFetchableUrl(string $url): bool
    {
        return WebmentionFetcher::isFetchableUrl($url);
    }
}
