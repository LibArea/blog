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

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/page-cache-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
        PageCache::useDir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        PageCache::useDir(null);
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

    public function testFlushRemovesEverything(): void
    {
        $this->cache('/', 'home');
        $this->cache('/archive', 'archive');

        PageCache::flush();

        $this->assertNull($this->read('/'));
        $this->assertNull($this->read('/archive'));
    }

    private function cache(string $uri, string $html): void
    {
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['HTTP_HOST'] = 'cache.test';
        PageCache::write(PageCache::key(), $html);
    }

    private function read(string $uri): ?array
    {
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['HTTP_HOST'] = 'cache.test';

        return PageCache::read(PageCache::key());
    }
}
