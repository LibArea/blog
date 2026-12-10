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
 * Инвалидация: точечная — `forget()` по путям страниц (пост, его категории и теги, главная);
 * полная `flush()` остаётся для админки и случаев, когда неизвестно, что именно затронуто.
 * TTL — страховка на случай пропущенной инвалидации.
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

    /** Каталог кэша; null — штатный storage/cache/pages (подмена нужна тестам). */
    private static ?string $dirOverride = null;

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

            // Индекс путь → ключ нужен для точечной инвалидации: ключ — это sha1.
            $index = self::readIndex();
            $index[$key] = self::currentPath();
            self::writeIndex($index);
        } else {
            @unlink($tmp);
        }
    }

    /** @return array<string, string> ключ файла => путь страницы */
    private static function readIndex(): array
    {
        $raw = @file_get_contents(self::indexPath());
        $data = $raw === false ? null : json_decode($raw, true);

        if (!is_array($data)) {
            return [];
        }

        $index = [];
        foreach ($data as $key => $path) {
            if (is_string($key) && is_string($path)) {
                $index[$key] = $path;
            }
        }

        return $index;
    }

    /** @param array<string, string> $index */
    private static function writeIndex(array $index): void
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }

        $json = json_encode($index, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($json)) {
            @file_put_contents(self::indexPath(), $json, LOCK_EX);
        }
    }

    private static function indexPath(): string
    {
        return self::dir() . '/index.json';
    }

    /** Путь текущего запроса без query — то, что попадает в индекс. */
    private static function currentPath(): string
    {
        return self::normalizePath((string) ($_SERVER['REQUEST_URI'] ?? '/'));
    }

    /** Полная очистка: крайняя мера, когда неизвестно, что именно изменилось. */
    public static function flush(): void
    {
        foreach (glob(self::dir() . '/*.html') ?: [] as $file) {
            @unlink($file);
        }

        @unlink(self::indexPath());
    }

    /**
     * Точечная инвалидация: удалить страницы, чей путь совпадает с одним из префиксов.
     *
     * Префикс — это путь без query: '/vtoraya-zapis' удалит и её страницы пагинации,
     * '/category/php' не заденет '/categories'. Корень '/' — только главная.
     *
     * @param array<int, string> $paths
     * @return int число удалённых страниц
     */
    public static function forget(array $paths): int
    {
        $prefixes = [];
        foreach ($paths as $path) {
            $normalized = self::normalizePath($path);
            if ($normalized !== '') {
                $prefixes[$normalized] = true;
            }
        }

        if ($prefixes === []) {
            return 0;
        }

        $index = self::readIndex();

        // Индекс потерян, а страницы есть — точный адрес неизвестен, чистим целиком.
        if ($index === []) {
            if ((glob(self::dir() . '/*.html') ?: []) !== []) {
                self::flush();
            }

            return 0;
        }

        $removed = 0;

        foreach ($index as $key => $path) {
            if (!self::matches($path, $prefixes)) {
                continue;
            }

            @unlink(self::path($key));
            unset($index[$key]);
            $removed++;
        }

        if ($removed > 0) {
            self::writeIndex($index);
        }

        return $removed;
    }

    /** @param array<string, true> $prefixes */
    private static function matches(string $path, array $prefixes): bool
    {
        if (isset($prefixes[$path])) {
            return true;
        }

        foreach ($prefixes as $prefix => $_) {
            if ($prefix !== '/' && str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    private static function normalizePath(string $path): string
    {
        $path = parse_url(trim($path), PHP_URL_PATH);
        $path = is_string($path) ? $path : '/';
        $path = '/' . ltrim($path, '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    /** Удалить записи старше TTL. Возвращает число удалённых файлов. */
    public static function purgeExpired(): int
    {
        $removed = 0;
        $index = self::readIndex();
        $changed = false;

        foreach (glob(self::dir() . '/*.html') ?: [] as $file) {
            if (time() - (int) filemtime($file) > self::TTL && @unlink($file)) {
                $removed++;
            }
        }

        // Индекс не должен ссылаться на удалённые файлы.
        foreach ($index as $key => $_) {
            if (!is_file(self::path($key))) {
                unset($index[$key]);
                $changed = true;
            }
        }

        if ($changed) {
            self::writeIndex($index);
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
        return self::$dirOverride ?? dirname(__DIR__, 3) . '/storage/cache/pages';
    }

    /** Подменить каталог кэша (тесты). null — вернуть штатный. */
    public static function useDir(?string $dir): void
    {
        self::$dirOverride = $dir;
    }

    private static function path(string $key): string
    {
        return self::dir() . '/' . $key . '.html';
    }
}
