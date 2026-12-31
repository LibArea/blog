<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Models\EntryAdminQuery;
use App\Services\Content\EntryTypes;
use App\Services\Http\Url;

/**
 * IndexNow: уведомляет Яндекс и Bing об изменениях URL.
 *
 * Ключ и файл `public/{key}.txt` создаются автоматически. Уведомления
 * отправляются только для опубликованных записей; ошибки сети не ломают
 * сохранение записи.
 */
final class IndexNow
{
    public function __construct(private readonly EntryAdminQuery $entryAdminQuery)
    {
    }

    public const ENDPOINT = 'https://api.indexnow.org/indexnow';

    private const TIMEOUT = 4;

    public static function enabled(): bool
    {
        try {
            return \App\Repositories\SettingsLocator::get()->flag('seo.indexnow_enabled');
        } catch (\Throwable) {
            return false;
        }
    }

    public static function key(): string
    {
        $key = '';
        try {
            $key = trim((string) \App\Repositories\SettingsLocator::get()->get('seo.indexnow_key', ''));
        } catch (\Throwable) {
            // База недоступна — ниже создадим временный ключ без сохранения.
        }

        if (!self::validKey($key)) {
            $key = self::generateKey();
            try {
                \App\Repositories\SettingsLocator::get()->set('seo.indexnow_key', $key);
            } catch (\Throwable) {
                // Ключ всё равно вернём, файл попробуем записать.
            }
        }

        self::ensureKeyFile($key);

        return $key;
    }

    public static function validKey(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9-]{8,128}$/', $key) === 1;
    }

    public static function generateKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Нормализовать введённый ключ; пустой или неверный заменить на сохранённый/новый. */
    public static function normalizeKey(string $raw): string
    {
        $raw = trim($raw);
        if (self::validKey($raw)) {
            self::ensureKeyFile($raw);

            return $raw;
        }

        $existing = '';
        try {
            $existing = trim((string) \App\Repositories\SettingsLocator::get()->get('seo.indexnow_key', ''));
        } catch (\Throwable) {
            // нет базы — ниже сгенерируем новый
        }

        if (self::validKey($existing)) {
            self::ensureKeyFile($existing);

            return $existing;
        }

        $key = self::generateKey();
        self::ensureKeyFile($key);

        return $key;
    }

    public static function keyFileUrl(string $key = ''): string
    {
        $key = $key !== '' ? $key : self::key();

        return Url::absoluteFromApp('/' . $key . '.txt');
    }

    public static function ensureKeyFile(string $key): void
    {
        if (!self::validKey($key)) {
            return;
        }

        $path = dirname(__DIR__, 3) . '/public/' . $key . '.txt';
        if (is_file($path) && trim((string) @file_get_contents($path)) === $key) {
            return;
        }

        @file_put_contents($path, $key);
    }

    /**
     * Отправить один или несколько URL в IndexNow.
     *
     * @param array<int, string> $urls
     * @return array{ok:bool,status:int,error:string,sent:int}
     */
    public static function pingUrls(array $urls): array
    {
        if (!self::enabled()) {
            return ['ok' => false, 'status' => 0, 'error' => 'IndexNow выключен в настройках SEO.', 'sent' => 0];
        }

        $urls = array_values(array_unique(array_filter(
            array_map('trim', $urls),
            static fn (string $url): bool => preg_match('#^https?://#i', $url) === 1
        )));

        if ($urls === []) {
            return ['ok' => false, 'status' => 0, 'error' => 'Нет URL для отправки.', 'sent' => 0];
        }

        $key = self::key();
        $host = Url::appHost();
        if ($host === '') {
            return ['ok' => false, 'status' => 0, 'error' => 'Не задан APP_URL сайта.', 'sent' => 0];
        }

        $body = json_encode([
            'host' => $host,
            'key' => $key,
            'keyLocation' => self::keyFileUrl($key),
            'urlList' => array_slice($urls, 0, 10000),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (!is_string($body)) {
            return ['ok' => false, 'status' => 0, 'error' => 'Не удалось собрать запрос.', 'sent' => 0];
        }

        $response = self::postJson(self::ENDPOINT, $body);
        if ($response['status'] >= 200 && $response['status'] < 300) {
            return ['ok' => true, 'status' => $response['status'], 'error' => '', 'sent' => count($urls)];
        }

        $error = $response['error'] !== '' ? $response['error'] : 'HTTP ' . $response['status'];
        self::log('IndexNow: ' . $error . ' (' . count($urls) . ' URL)');

        return ['ok' => false, 'status' => $response['status'], 'error' => $error, 'sent' => 0];
    }

    /** Хук post.saved: отправить URL опубликованной записи. */
    public function notifyPostSaved(int $id): void
    {
        try {
            if (!self::enabled()) {
                return;
            }

            $row = $this->postRow($id);
            if ($row === null) {
                return;
            }

            $url = self::publicUrl($row, false);
            if ($url !== null) {
                self::pingUrls([$url]);
            }
        } catch (\Throwable) {
            // Уведомление поисковику не должно ломать сохранение записи.
        }
    }

    /** Хук post.deleted: сообщить поисковикам, что адрес больше не актуален. */
    public function notifyPostDeleted(int $id): void
    {
        try {
            if (!self::enabled()) {
                return;
            }

            $row = $this->postRow($id);
            if ($row === null) {
                return;
            }

            $url = self::publicUrl($row, true);
            if ($url !== null) {
                self::pingUrls([$url]);
            }
        } catch (\Throwable) {
            // см. notifyPostSaved()
        }
    }

    /** @return array<string, mixed>|null */
    private function postRow(int $id): ?array
    {
        try {
            $row = $this->entryAdminQuery->indexRow($id);
        } catch (\Throwable) {
            return null;
        }

        return is_array($row) && $row !== [] ? $row : null;
    }

    /** @param array<string, mixed> $row */
    private static function publicUrl(array $row, bool $deleted): ?string
    {
        $slug = trim((string) ($row['slug'] ?? ''));
        if ($slug === '') {
            return null;
        }
        if (($row['visibility'] ?? \App\Services\Content\EntryAccess::PUBLIC) !== \App\Services\Content\EntryAccess::PUBLIC) {
            return null;
        }
        if ($deleted) {
            if (!empty($row['deleted_at']) && (string) ($row['status'] ?? '') !== 'published') {
                return null;
            }
        } elseif ((string) ($row['status'] ?? '') !== 'published' || !empty($row['deleted_at'])) {
            return null;
        }

        if (!$deleted && !empty($row['published_at'])) {
            $published = strtotime((string) $row['published_at']);
            if ($published !== false && $published > time() + 60) {
                return null;
            }
        }

        $type = (string) ($row['type'] ?? 'post');

        return Url::absoluteFromApp(EntryTypes::url($type, $slug));
    }

    /**
     * @return array{status:int,error:string}
     */
    private static function postJson(string $url, string $body): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                return ['status' => 0, 'error' => 'curl_init failed'];
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8', 'Accept: application/json'],
                CURLOPT_TIMEOUT => self::TIMEOUT,
                CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            ]);
            $result = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = $result === false ? (string) curl_error($ch) : '';
            curl_close($ch);

            return ['status' => $status, 'error' => $error];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json; charset=utf-8\r\nAccept: application/json\r\n",
                'content' => $body,
                'timeout' => self::TIMEOUT,
                'ignore_errors' => true,
            ],
        ]);
        $result = @file_get_contents($url, false, $context);
        $status = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m) === 1) {
            $status = (int) $m[1];
        }

        return ['status' => $status, 'error' => $result === false ? 'request failed' : ''];
    }

    private static function log(string $message): void
    {
        $dir = dirname(__DIR__, 3) . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($dir . '/indexnow.log', '[' . date('c') . '] ' . $message . PHP_EOL, FILE_APPEND);
    }
}
