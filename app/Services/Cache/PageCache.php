<?php

declare(strict_types=1);

namespace App\Services\Cache;

use App\Services\I18n\TranslatorService;

/**
 * Страничный кэш для анонимных GET-запросов.
 *
 * Готовый HTML складывается в storage/cache/pages и отдаётся без запросов
 * к базе и без рендера Twig. Условия кэширования:
 *   - метод GET;
 *   - у посетителя нет cookie сессии (значит, он не авторизован);
 *   - ответ — HTML со статусом 200.
 *
 * Инвалидация: любой POST/PUT/DELETE очищает кэш целиком, плюс TTL
 * как страховка. Для личного блога этого достаточно и это предсказуемо.
 */
final class PageCache
{
    /** Время жизни записи, секунды. */
    private const TTL = 600;

    /**
     * Предел числа файлов. Случайные query-строки от краулеров иначе
     * заполняют диск: при переполнении кэш очищается целиком.
     */
    private const MAX_FILES = 300;

    /** Ответы вроде превью черновика не кэшируются. */
    private static bool $disabled = false;

    /** Запретить кэширование текущего ответа. */
    public static function disable(): void
    {
        self::$disabled = true;
    }

    public static function allowed(): bool
    {
        if (self::$disabled) {
            return false;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            return false;
        }

        $name = (string) (ini_get('session.name') ?: 'PHPSESSID');

        return empty($_COOKIE[$name]) && empty($_COOKIE['PHPSESSID']);
    }

    /**
     * Ключ страницы: адрес с query-строкой и язык интерфейса.
     *
     * Язык обязателен в ключе: без него первый англоязычный посетитель
     * закэшировал бы английскую версию для всех.
     */
    public static function key(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $locale = TranslatorService::instance()->locale();
        // Хост в ключе: canonical/og/ссылки строятся от HTTP_HOST, поэтому
        // ответ, сгенерированный для чужого Host, не должен отдаваться другим.
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));

        return sha1($locale . '|' . $host . '|' . $uri);
    }

    /**
     * @return array{html:string,mtime:int}|null
     */
    public static function read(string $key): ?array
    {
        $file = self::path($key);

        if (!is_file($file)) {
            return null;
        }

        $mtime = (int) filemtime($file);
        if (time() - $mtime > self::TTL) {
            @unlink($file);

            return null;
        }

        $html = @file_get_contents($file);
        if ($html === false || $html === '') {
            return null;
        }

        return ['html' => $html, 'mtime' => $mtime];
    }

    public static function write(string $key, string $html): void
    {
        // Слишком длинный query — почти наверняка мусор от сканеров.
        if (strlen((string) ($_SERVER['QUERY_STRING'] ?? '')) > 200) {
            return;
        }

        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }

        if (count(glob($dir . '/*.html') ?: []) >= self::MAX_FILES) {
            self::flush();
        }

        $file = self::path($key);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (@file_put_contents($tmp, $html) !== false) {
            @rename($tmp, $file);
        } else {
            @unlink($tmp);
        }
    }

    /** Полная очистка: вызывается на любое изменение данных. */
    public static function flush(): void
    {
        foreach (glob(self::dir() . '/*.html') ?: [] as $file) {
            @unlink($file);
        }
    }

    /** Удалить записи старше TTL. Возвращает число удалённых файлов. */
    public static function purgeExpired(): int
    {
        $removed = 0;

        foreach (glob(self::dir() . '/*.html') ?: [] as $file) {
            if (time() - (int) filemtime($file) > self::TTL && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    public static function etag(string $html): string
    {
        return '"' . sha1($html) . '"';
    }

    /** Сколько браузер может держать страницу без запроса к серверу. */
    public static function maxAge(): int
    {
        return 30;
    }

    private static function dir(): string
    {
        return dirname(__DIR__, 3) . '/storage/cache/pages';
    }

    private static function path(string $key): string
    {
        return self::dir() . '/' . $key . '.html';
    }
}
