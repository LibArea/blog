<?php

declare(strict_types=1);

use App\Services\Cache\PageCache;
use PHPUnit\Framework\TestCase;

/**
 * Точечная инвалидация страничного кэша: префиксы путей, границы слагов,
 * удаление только затронутых страниц.
 */
final class PageCacheTest extends TestCase
{
    private string $dir = '';

    /** @var array<string, string> */
    private array $cookies = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/page-cache-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
        PageCache::useDir($this->dir);
        PageCache::resetTags();
        PageCache::resetContext();
        PageCache::setPost(0);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['QUERY_STRING'] = '';
        $this->cookies = $_COOKIE;
        $_COOKIE = [];
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        PageCache::useDir(null);
        PageCache::resetTags();
        PageCache::resetContext();
        PageCache::setPost(0);
        $_COOKIE = $this->cookies;
    }

    public function testForgetRemovesOnlyMatchingPath(): void
    {
        $this->cache('/vtoraya-zapis', 'post');
        $this->cache('/vtoraya-zapis?page=2', 'post page 2');
        $this->cache('/archive', 'archive');
        $this->cache('/', 'home');

        $this->assertSame(2, PageCache::forget(['/vtoraya-zapis']));

        $this->assertNull($this->read('/vtoraya-zapis'));
        $this->assertNull($this->read('/vtoraya-zapis?page=2'));
        $this->assertNotNull($this->read('/archive'));
        $this->assertNotNull($this->read('/'));
    }

    public function testPrefixDoesNotTouchNeighbourSlug(): void
    {
        $this->cache('/category/php', 'category php');
        $this->cache('/categories', 'categories list');

        $this->assertSame(1, PageCache::forget(['/category/php']));
        $this->assertNull($this->read('/category/php'));
        $this->assertNotNull($this->read('/categories'), 'список категорий не должен удаляться');
    }

    public function testHomePrefixRemovesOnlyHome(): void
    {
        $this->cache('/', 'home');
        $this->cache('/archive', 'archive');

        $this->assertSame(1, PageCache::forget(['/']));
        $this->assertNull($this->read('/'));
        $this->assertNotNull($this->read('/archive'));
    }

    public function testForgetWithoutMatchesKeepsPages(): void
    {
        $this->cache('/archive', 'archive');

        $this->assertSame(0, PageCache::forget(['/contact']));
        $this->assertNotNull($this->read('/archive'));
    }

    public function testForgetTagsRemovesOnlyMatchingPages(): void
    {
        $this->cache('/archive', 'archive');
        $this->cache('/', 'home');
        $this->cache('/category/php', 'category php', ['term:5']);
        $this->cache('/tag/php', 'tag php', ['post:42']);

        $this->assertSame(1, PageCache::forgetTags(['term:5']));
        $this->assertNull($this->read('/category/php'));
        $this->assertNotNull($this->read('/archive'));
        $this->assertNotNull($this->read('/'));
        $this->assertNotNull($this->read('/tag/php'));

        $this->assertSame(1, PageCache::forgetTags(['post:42']));
        $this->assertNull($this->read('/tag/php'));
        $this->assertNotNull($this->read('/archive'));
    }

    public function testBasePathTagsInvalidateOnlySection(): void
    {
        $this->cache('/', 'home');
        $this->cache('/archive', 'archive');

        $this->assertSame(1, PageCache::forgetTags(['listing:home']));
        $this->assertNull($this->read('/'));
        $this->assertNotNull($this->read('/archive'));
    }

    public function testPathSlugTagsInvalidateTermPages(): void
    {
        $this->cache('/category/php', 'category php');
        $this->cache('/categories', 'categories list');

        $this->assertSame(1, PageCache::forgetTags(['term:category:php']));
        $this->assertNull($this->read('/category/php'));
        $this->assertNotNull($this->read('/categories'));
    }

    public function testLocalizedHomeAndArchiveAreInvalidatedBySectionTags(): void
    {
        \App\Services\I18n\ContentI18n::useConfig([
            'default_locale' => 'ru',
            'locales' => ['ru', 'en'],
            'url' => ['strategy' => 'prefix', 'default_locale_prefix' => false],
        ]);

        try {
            foreach (['/', '/en', '/archive', '/en/archive'] as $path) {
                $this->cache($path, 'page ' . $path);
            }

            $removed = PageCache::forgetTags(\App\Services\Cache\CacheInvalidator::forComment(71));
            $this->assertSame(4, $removed);

            foreach (['/', '/en', '/archive', '/en/archive'] as $path) {
                $this->assertNull($this->read($path), $path);
            }
        } finally {
            \App\Services\I18n\ContentI18n::clear();
        }
    }

    public function testSetPostAddsPostTag(): void
    {
        $_SERVER['REQUEST_URI'] = '/post';
        $_SERVER['HTTP_HOST'] = 'cache.test';
        PageCache::setPost(77);
        PageCache::write(PageCache::key(), 'post');

        $this->assertSame(77, PageCache::postIdFor(PageCache::key()));
        $this->assertSame(1, PageCache::forgetTags(['post:77']));
        $this->assertNull($this->read('/post'));
    }

    public function testUnknownTagKeepsPages(): void
    {
        $this->cache('/archive', 'archive');

        $this->assertSame(0, PageCache::forgetTags(['term:999']));
        $this->assertNotNull($this->read('/archive'));
    }

    public function testTagInvalidationWithoutIndexFlushesPages(): void
    {
        $this->cache('/', 'home');
        @unlink($this->dir . '/index.json');

        $this->assertSame(0, PageCache::forgetTags(['listing:home']));
        $this->assertNull($this->read('/'));
    }

    public function testFlushRemovesEverything(): void
    {
        $this->cache('/', 'home');
        $this->cache('/archive', 'archive');

        PageCache::flush();

        $this->assertNull($this->read('/'));
        $this->assertNull($this->read('/archive'));
    }

    public function testOnlyWhitelistedQueryIsCacheable(): void
    {
        $this->assertTrue($this->allowed('/list?page=2'));
        $this->assertTrue($this->allowed('/search?q=php'));
        $this->assertTrue($this->allowed('/list?page=2&q=php'));
        $this->assertTrue($this->allowed('/post?comments=best'));

        $this->assertFalse($this->allowed('/post?utm_source=telegram'));
        $this->assertFalse($this->allowed('/post?preview=1'));
        $this->assertFalse($this->allowed('/list?page=2&fbclid=abc'));
        $this->assertFalse($this->allowed('/post?page=2&random=x'));
    }

    public function testKeyWithoutContextFallsBackInCliAndUsesContextWhenSet(): void
    {
        $_SERVER['REQUEST_URI'] = '/context-check';
        $_SERVER['HTTP_HOST'] = 'cache.test';

        $fallback = PageCache::key();
        PageCache::setContext('default', '|theme.css:1', '');
        $themed = PageCache::key();
        PageCache::setContext('default', '|theme.css:2', '');
        $cssChanged = PageCache::key();
        PageCache::setContext('default', '|theme.css:1', 'visitor-a');
        $actorChanged = PageCache::key();

        $this->assertNotSame($fallback, $themed);
        $this->assertNotSame($themed, $cssChanged);
        $this->assertNotSame($themed, $actorChanged);
    }

    public function testQueryOrderAndEmptyValuesGiveSameKey(): void
    {
        $this->assertSame(
            $this->keyOf('/list?page=2&q=php'),
            $this->keyOf('/list?q=php&page=2')
        );
        $this->assertSame($this->keyOf('/list'), $this->keyOf('/list?page='));
        $this->assertNotSame($this->keyOf('/list?page=2'), $this->keyOf('/list?page=3'));
    }

    public function testOverflowEvictsOldestInsteadOfEverything(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $this->cache('/page-' . $i, 'html ' . $i);
        }

        // Старшинство задаём вручную: glob отдаёт файлы в порядке файловой системы.
        // Укладываемся в TTL (600 секунд), иначе read() удалит записи как протухшие.
        $base = time() - 400;
        for ($i = 0; $i < 300; $i++) {
            touch($this->fileOf('/page-' . $i), $base + $i);
        }

        $this->cache('/page-300', 'html 300');

        $this->assertNull($this->read('/page-0'), 'самая старая запись должна уйти');
        $this->assertNull($this->read('/page-59'));
        $this->assertNotNull($this->read('/page-60'), 'свежие записи остаются');
        $this->assertNotNull($this->read('/page-299'));
        $this->assertNotNull($this->read('/page-300'));

        $files = glob($this->dir . '/*.html') ?: [];
        $this->assertLessThan(300, count($files), 'кэш не должен очищаться целиком');
        $this->assertGreaterThan(200, count($files), 'вытесняется только часть');
    }

    /** Nonce в HTML заменяется меткой при записи и подставляется заново при отдаче. */
    public function testNonceIsReplacedWithPlaceholderAndBack(): void
    {
        $nonce = \App\Services\Security\Csp::nonce();
        $html = '<style nonce="' . $nonce . '">.x{}</style>';

        $stored = PageCache::normalize($html);
        $this->assertStringNotContainsString($nonce, $stored);
        $this->assertStringContainsString('{{CSP_NONCE}}', $stored);
        $this->assertSame($html, PageCache::render($stored));
    }

    private function allowed(string $uri): bool
    {
        $query = (string) parse_url($uri, PHP_URL_QUERY);
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['QUERY_STRING'] = $query;

        return PageCache::allowed();
    }

    private function keyOf(string $uri): string
    {
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['HTTP_HOST'] = 'cache.test';

        return PageCache::key();
    }

    private function fileOf(string $uri): string
    {
        return $this->dir . '/' . $this->keyOf($uri) . '.html';
    }

    /** @param array<int, string> $tags */
    private function cache(string $uri, string $html, array $tags = []): void
    {
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['HTTP_HOST'] = 'cache.test';
        if ($tags !== []) {
            PageCache::addTags($tags);
        }
        PageCache::write(PageCache::key(), $html);
    }

    private function read(string $uri): ?array
    {
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['HTTP_HOST'] = 'cache.test';

        return PageCache::read(PageCache::key());
    }
}
