<?php

declare(strict_types=1);

namespace App\Services\Cache;

use App\Services\I18n\ContentLocale;
use App\Services\I18n\TranslatorService;

/**
 * Страничный кэш для анонимных GET-запросов.
 *
 * Готовый HTML складывается в storage/cache/pages и отдаётся без запросов
 * к базе и без рендера Twig. Ключ зависит от языка, хоста, темы и mtime её
 * CSS-файлов, версии приложения и включённости реакций. Условия кэширования:
 *   - метод GET;
 *   - у посетителя нет cookie сессии (значит, он не авторизован);
 *   - ответ — HTML со статусом 200.
 *
 * Инвалидация: точечная — `forgetTags()` по тегам сущностей (пост, термин, автор, раздел)
 * и `forget()` по путям страниц; полная `flush()` остаётся для админки и случаев,
 * когда неизвестно, что именно затронуто.
 * TTL — страховка на случай пропущенной инвалидации.
 */
final class PageCache
{
    /** Время жизни записи, секунды. */
    private const TTL = 600;

    /**
     * Предел числа файлов. При переполнении вытесняются самые старые записи
     * (LRU-подобно), а не весь кэш: иначе один обходчик с query-строками
     * обнулял бы страницы всем читателям.
     */
    private const MAX_FILES = 300;

    /** Доля записей, удаляемых за одно вытеснение. */
    private const EVICT_SHARE = 0.2;

    /**
     * Query-параметры, с которыми страницу можно кэшировать. Остальные
     * (utm_*, fbclid, preview, произвольный мусор) — не кэшируются вовсе:
     * без этого ключ принимал бесконечное число вариантов.
     */
    private const CACHEABLE_QUERY = ['page', 'q', 'sort', 'comments'];

    /**
     * Метка одноразового CSP-nonce в сохранённом HTML.
     *
     * Nonce генерируется на запрос, поэтому в кэше его быть не может:
     * при записи значение заменяется меткой, при отдаче — на nonce текущего
     * запроса. Иначе `<style nonce="…">` из кэша не совпал бы с заголовком CSP.
     */
    private const NONCE_PLACEHOLDER = '{{CSP_NONCE}}';

    /** Контекст запроса для ключа и тегов (заполняет ControllerEvent из DI-контейнера). */
    private static ?string $contextTheme = null;

    private static string $contextThemeCss = '';

    private static string $contextActor = '';

    /** Ответы вроде превью черновика не кэшируются. */
    private static bool $disabled = false;

    /** Каталог кэша; null — штатный storage/cache/pages (подмена нужна тестам). */
    private static ?string $dirOverride = null;

    /** Запись, чья страница сейчас рендерится: ей засчитывается просмотр. */
    private static ?int $postId = null;

    /** @var array<string, true> теги, добавленные текущим контроллером */
    private static array $requestTags = [];

    /**
     * Задать тему, отпечаток её CSS и ключ посетителя на время запроса.
     * Контекст вычисляет ControllerEvent через контейнер; сам кэш к нему
     * не обращается.
     */
    public static function setContext(string $theme, string $themeCss = '', string $actor = ''): void
    {
        self::$contextTheme = $theme;
        self::$contextThemeCss = $themeCss;
        self::$contextActor = $actor;
    }

    /** Сбросить контекст запроса (тесты и завершение запроса). */
    public static function resetContext(): void
    {
        self::$contextTheme = null;
        self::$contextThemeCss = '';
        self::$contextActor = '';
    }

    /**
     * Добавить теги к сохраняемой странице.
     *
     * @param array<int, string> $tags
     */
    public static function addTags(array $tags): void
    {
        foreach ($tags as $tag) {
            $tag = trim($tag);
            if ($tag !== '') {
                self::$requestTags[$tag] = true;
            }
        }
    }

    public static function addTag(string $tag): void
    {
        self::addTags([$tag]);
    }

    public static function resetTags(): void
    {
        self::$requestTags = [];
    }

    /** Отметить запись текущего рендера (вызывается публичной страницей записи). */
    public static function setPost(int $postId): void
    {
        self::$postId = $postId > 0 ? $postId : null;
    }

    /** Запись, чья страница отрендерена в этом запросе (или null). */
    public static function postId(): ?int
    {
        return self::$postId;
    }

    /** Запись, чья страница лежит в кэше под этим ключом (для учёта просмотра). */
    public static function postIdFor(string $key): ?int
    {
        $raw = @file_get_contents(self::metaPath($key));
        $raw = $raw === false ? '' : trim($raw);

        return ctype_digit($raw) && (int) $raw > 0 ? (int) $raw : null;
    }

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

        return empty($_COOKIE[$name]) && empty($_COOKIE['PHPSESSID']) && self::cacheableQuery();
    }

    /**
     * Есть ли в адресе только известные query-параметры.
     *
     * `/post?utm_source=x` и `/post?preview=1` не кэшируются: первый плодит
     * бессмысленные варианты, второй отдаёт непубличное содержимое.
     */
    private static function cacheableQuery(): bool
    {
        // Некоторые SAPI отдают QUERY_STRING вместе с ведущим «?».
        $query = ltrim((string) ($_SERVER['QUERY_STRING'] ?? ''), '?');

        if ($query === '') {
            return true;
        }

        parse_str($query, $params);

        foreach (array_keys($params) as $name) {
            if (!in_array((string) $name, self::CACHEABLE_QUERY, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ключ страницы: адрес с query-строкой и язык интерфейса.
     *
     * Язык обязателен в ключе: без него первый англоязычный посетитель
     * закэшировал бы английскую версию для всех.
     */
    public static function key(): string
    {
        if (self::$contextTheme === null && PHP_SAPI !== 'cli') {
            throw new \RuntimeException('PageCache::setContext() must be called before PageCache::key().');
        }

        $uri = self::normalizeUri((string) ($_SERVER['REQUEST_URI'] ?? '/'));
        $locale = TranslatorService::instance()->locale();
        // Хост в ключе: canonical/og/ссылки строятся от HTTP_HOST, поэтому
        // ответ, сгенерированный для чужого Host, не должен отдаваться другим.
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        // Тема и версии её CSS в ключе: после правки theme.css старый HTML
        // не должен отдаваться до истечения TTL. Контекст задаёт ControllerEvent.
        $theme = self::$contextTheme ?? '';
        $themeCss = self::$contextTheme === null ? '' : self::$contextThemeCss;

        // Версия приложения в ключе: после обновления файлов старая разметка
        // (например, инлайн-стиль без nonce) не должна отдаваться из кэша.
        $version = '';
        $versionFile = dirname(__DIR__, 3) . '/VERSION';
        if (is_file($versionFile)) {
            $version = trim((string) @file_get_contents($versionFile));
        }

        // Активная реакция гостя зависит от посетителя (IP+UA): при включённых
        // реакциях такой HTML нельзя делить между разными гостями.
        $actor = self::$contextTheme === null ? '' : self::$contextActor;

        return sha1($locale . '|' . $host . '|' . $theme . $themeCss . '|' . $version . '|' . $actor . '|' . $uri);
    }

    /** Заменить nonce текущего запроса меткой — так HTML сохраняется в кэш. */
    public static function normalize(string $html): string
    {
        $nonce = \App\Services\Security\Csp::nonce();

        return $nonce !== '' ? str_replace($nonce, self::NONCE_PLACEHOLDER, $html) : $html;
    }

    /** Подставить nonce текущего запроса вместо метки — так HTML отдаётся. */
    public static function render(string $html): string
    {
        return str_replace(self::NONCE_PLACEHOLDER, \App\Services\Security\Csp::nonce(), $html);
    }

    /**
     * Канонический адрес для ключа: путь и только разрешённые параметры
     * в стабильном порядке. `/list?page=2&q=a` и `/list?q=a&page=2` — одна
     * запись, а пустые значения не плодят варианты.
     */
    private static function normalizeUri(string $uri): string
    {
        $parts = parse_url($uri);

        if (!is_array($parts)) {
            return '/';
        }

        $path = (string) ($parts['path'] ?? '/');
        $query = (string) ($parts['query'] ?? '');

        if ($query === '') {
            return $path;
        }

        parse_str($query, $params);
        $keep = [];

        foreach (self::CACHEABLE_QUERY as $name) {
            if (!isset($params[$name]) || !is_scalar($params[$name])) {
                continue;
            }

            $value = trim((string) $params[$name]);
            if ($value !== '') {
                $keep[$name] = $value;
            }
        }

        if ($keep === []) {
            return $path;
        }

        ksort($keep);

        return $path . '?' . http_build_query($keep);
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
            self::$requestTags = [];

            return;
        }

        // Страховка на случай вызова в обход allowed(): неизвестные параметры
        // в адресе не должны попадать в кэш ни под каким ключом.
        if (!self::cacheableQuery()) {
            self::$requestTags = [];

            return;
        }

        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }

        $stored = self::normalize($html);
        $tags = self::collectTags();

        self::withIndexLock(static function () use ($key, $dir, $stored, $tags): void {
            if (count(glob($dir . '/*.html') ?: []) >= self::MAX_FILES) {
                self::evictLocked();
            }

            $file = self::path($key);
            $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';

            if (@file_put_contents($tmp, $stored) !== false) {
                @rename($tmp, $file);

                // Рядом с HTML — id записи: по нему засчитывается просмотр при отдаче из кэша.
                if (self::$postId !== null) {
                    @file_put_contents(self::metaPath($key), (string) self::$postId);
                } else {
                    @unlink(self::metaPath($key));
                }

                // Индекс хранит путь и теги страницы: ключ — это sha1.
                $index = self::readIndex();
                $index[$key] = ['path' => self::currentPath(), 'tags' => $tags];
                self::writeIndex($index);
            } else {
                @unlink($tmp);
            }
        });

        self::$requestTags = [];
    }

    /**
     * Теги страницы: автоматические (язык, тема, раздел по пути, post id)
     * и явно добавленные контроллером.
     *
     * @return list<string>
     */
    private static function collectTags(): array
    {
        $tags = [];

        try {
            $locale = TranslatorService::instance()->locale();
            if ($locale !== '') {
                $tags[] = CacheTags::locale($locale);
            }
        } catch (\Throwable) {
            // Вне приложения тег локали не обязателен.
        }

        try {
            $locale = ContentLocale::current();
            if ($locale !== '') {
                $tags[] = CacheTags::contentLocale($locale);
            }
        } catch (\Throwable) {
        }

        $path = self::currentPath();
        foreach (self::pathTags($path) as $tag) {
            $tags[] = $tag;
        }

        if (self::$postId !== null) {
            $tags[] = CacheTags::post(self::$postId);
        }

        foreach (array_keys(self::$requestTags) as $tag) {
            $tags[] = $tag;
        }

        $theme = self::$contextTheme ?? '';
        if ($theme !== '') {
            $tags[] = CacheTags::theme($theme);
        }

        return array_values(array_unique($tags));
    }

    /** @return list<string> */
    private static function pathTags(string $path): array
    {
        // Теги раздела общие для всех языков: языковой префикс (/en) в пути не мешает.
        $parsed = \App\Services\I18n\ContentLocale::parsePath($path);
        $routePath = $parsed['path'];
        $queryPos = strpos($routePath, '?');
        if ($queryPos !== false) {
            $routePath = substr($routePath, 0, $queryPos);
        }

        if ($routePath === '/') {
            return [CacheTags::HOME];
        }
        if ($routePath === '/archive' || str_starts_with($routePath, '/archive/')) {
            return [CacheTags::ARCHIVE];
        }
        if ($routePath === '/categories') {
            return [CacheTags::CATEGORIES];
        }
        if ($routePath === '/search') {
            return [CacheTags::SEARCH];
        }
        if ($routePath === '/questions' || str_starts_with($routePath, '/questions/ask')) {
            return [CacheTags::QUESTIONS];
        }
        if (preg_match('#^/category/([^/]+)$#', $routePath, $m) === 1) {
            return [CacheTags::termSlug('category', rawurldecode($m[1]))];
        }
        if (preg_match('#^/tag/([^/]+)$#', $routePath, $m) === 1) {
            return [CacheTags::termSlug('tag', rawurldecode($m[1]))];
        }
        if (preg_match('#^/author/([^/]+)$#', $routePath, $m) === 1) {
            return [CacheTags::author(rawurldecode($m[1]))];
        }

        return [];
    }

    /**
     * @return array<string, array{path:string, tags:list<string>}> ключ файла => запись индекса
     */
    private static function readIndex(): array
    {
        $raw = @file_get_contents(self::indexPath());
        $data = $raw === false ? null : json_decode($raw, true);

        if (!is_array($data)) {
            return [];
        }

        $index = [];
        foreach ($data as $key => $entry) {
            if (!is_string($key)) {
                continue;
            }
            if (is_string($entry)) {
                // Старый формат индекса: ключ => путь.
                $index[$key] = ['path' => $entry, 'tags' => []];
                continue;
            }
            if (!is_array($entry) || !is_string($entry['path'] ?? null)) {
                continue;
            }
            $tags = [];
            foreach ((array) ($entry['tags'] ?? []) as $tag) {
                if (is_string($tag) && $tag !== '') {
                    $tags[] = $tag;
                }
            }
            $index[$key] = ['path' => $entry['path'], 'tags' => array_values(array_unique($tags))];
        }

        return $index;
    }

    /** @param array<string, array{path:string, tags:list<string>}> $index */
    private static function writeIndex(array $index): void
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }

        $json = json_encode($index, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($json)) {
            $tmp = self::indexPath() . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $json) !== false) {
                @rename($tmp, self::indexPath());
            } else {
                @unlink($tmp);
            }
        }
    }

    /**
     * Выполнить изменение индекса под общей эксклюзивной блокировкой.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private static function withIndexLock(callable $callback): mixed
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return $callback();
        }

        $handle = @fopen($dir . '/index.lock', 'c');
        if ($handle === false) {
            return $callback();
        }

        try {
            if (@flock($handle, LOCK_EX)) {
                return $callback();
            }

            return $callback();
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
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
        self::withIndexLock(static function (): void {
            self::flushLocked();
        });
    }

    private static function flushLocked(): void
    {
        foreach (glob(self::dir() . '/*.html') ?: [] as $file) {
            @unlink($file);
        }

        foreach (glob(self::dir() . '/*.meta') ?: [] as $file) {
            @unlink($file);
        }

        @unlink(self::indexPath());
    }

    /**
     * Вытеснение самых старых записей вместо полной очистки.
     *
     * Краулер, гуляющий по ссылкам с query-строками, иначе обнулял бы кэш
     * всем читателям на каждом трёхсотом варианте адреса.
     */
    private static function evictLocked(): void
    {
        $files = glob(self::dir() . '/*.html') ?: [];
        if ($files === []) {
            return;
        }

        $stamps = [];
        foreach ($files as $file) {
            $stamps[$file] = (int) @filemtime($file);
        }
        asort($stamps);

        $remove = max(1, (int) ceil(count($stamps) * self::EVICT_SHARE));
        $removed = [];
        $count = 0;

        foreach (array_keys($stamps) as $file) {
            if ($count++ >= $remove) {
                break;
            }
            $removed[basename($file, '.html')] = true;
            @unlink($file);
            @unlink(self::metaPath(basename($file, '.html')));
        }

        if ($removed === []) {
            return;
        }

        // Убираем из индекса то, чего больше нет на диске: иначе forget()
        // будет искать удалённые ключи и не найдёт страницы для инвалидации.
        $index = self::readIndex();
        $kept = array_diff_key($index, $removed);

        if (count($kept) !== count($index)) {
            self::writeIndex($kept);
        }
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

        return self::withIndexLock(static function () use ($prefixes): int {
            $index = self::readIndex();

            // Индекс потерян, а страницы есть — точный адрес неизвестен, чистим целиком.
            if ($index === []) {
                if ((glob(self::dir() . '/*.html') ?: []) !== []) {
                    self::flushLocked();
                }

                return 0;
            }

            $removed = 0;

            foreach ($index as $key => $entry) {
                if (!self::matches($entry['path'], $prefixes)) {
                    continue;
                }

                @unlink(self::path($key));
                @unlink(self::metaPath($key));
                unset($index[$key]);
                $removed++;
            }

            if ($removed > 0) {
                self::writeIndex($index);
            }

            return $removed;
        });
    }

    /**
     * Точечная инвалидация по тегам: удалить страницы, помеченные любым из тегов.
     *
     * @param array<int, string> $tags
     * @return int число удалённых страниц
     */
    public static function forgetTags(array $tags): int
    {
        $wanted = [];
        foreach ($tags as $tag) {
            $tag = trim((string) $tag);
            if ($tag !== '') {
                $wanted[$tag] = true;
            }
        }

        if ($wanted === []) {
            return 0;
        }

        return self::withIndexLock(static function () use ($wanted): int {
            $index = self::readIndex();

            // Индекс потерян, а страницы есть — какими тегами они помечены, неизвестно.
            if ($index === []) {
                if ((glob(self::dir() . '/*.html') ?: []) !== []) {
                    self::flushLocked();
                }

                return 0;
            }

            $removed = 0;

            foreach ($index as $key => $entry) {
                $matched = false;
                foreach ($entry['tags'] as $tag) {
                    if (isset($wanted[$tag])) {
                        $matched = true;
                        break;
                    }
                }

                if (!$matched) {
                    continue;
                }

                @unlink(self::path($key));
                @unlink(self::metaPath($key));
                unset($index[$key]);
                $removed++;
            }

            if ($removed > 0) {
                self::writeIndex($index);
            }

            return $removed;
        });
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
        return self::withIndexLock(static function (): int {
            $removed = 0;
            $index = self::readIndex();
            $changed = false;

            foreach (glob(self::dir() . '/*.html') ?: [] as $file) {
                if (time() - (int) filemtime($file) > self::TTL && @unlink($file)) {
                    @unlink(self::metaPath(basename($file, '.html')));
                    $removed++;
                }
            }

            // Индекс не должен ссылаться на удалённые файлы.
            foreach ($index as $key => $_) {
                if (!is_file(self::path($key))) {
                    @unlink(self::metaPath($key));
                    unset($index[$key]);
                    $changed = true;
                }
            }

            if ($changed) {
                self::writeIndex($index);
            }

            return $removed;
        });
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

    private static function metaPath(string $key): string
    {
        return self::dir() . '/' . $key . '.meta';
    }
}
