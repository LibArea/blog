<?php

declare(strict_types=1);

use App\Services\Plugins\CapabilityRegistry;
use PHPUnit\Framework\TestCase;

/**
 * CapabilityRegistry: права, объявленные плагинами.
 *
 * Проверяет сырой сбор `capabilities` из plugin.json (без БД и без Gate),
 * объединение с правами ядра и очистку: то, что делает галки админки.
 */
final class CapabilityRegistryTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gigatool/capabilities-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        CapabilityRegistry::forget($this->dir);

        if ($this->dir !== '' && is_dir($this->dir)) {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($this->dir);
        }
    }

    /** Создать плагин с манифестом в сканируемой папке. */
    private function plugin(string $slug, array $manifest): void
    {
        $dir = $this->dir . '/' . $slug;
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/plugin.json', json_encode($manifest, JSON_UNESCAPED_UNICODE));
    }

    public function testDeclaredCapabilitiesAreCollected(): void
    {
        $this->plugin('reviews', ['name' => 'reviews', 'capabilities' => ['review.manage', 'review.publish']]);
        $this->plugin('news', ['name' => 'news', 'capabilities' => ['news.moderate']]);

        $declared = CapabilityRegistry::declared($this->dir);

        $this->assertSame(['review.manage', 'review.publish'], $declared['reviews']);
        $this->assertSame(['news.moderate'], $declared['news']);
    }

    public function testPluginWithoutCapabilitiesDeclaresNone(): void
    {
        $this->plugin('plain', ['name' => 'plain']);

        $this->assertSame([], CapabilityRegistry::declared($this->dir)['plain']);
    }

    public function testInvalidCapabilityNamesAreSkipped(): void
    {
        $this->plugin('bad', ['name' => 'bad', 'capabilities' => ['NoDot', '', 'a.b.c', 42, 'fine.one']]);

        $declared = CapabilityRegistry::declared($this->dir);

        $this->assertSame(['a.b.c', 'fine.one'], $declared['bad']);
    }

    public function testMergeWithCoreAddsPluginCaps(): void
    {
        $this->plugin('reviews', ['name' => 'reviews', 'capabilities' => ['review.manage']]);

        $merged = CapabilityRegistry::mergeWithCore(['content.edit', 'plugin.manage'], $this->dir);

        $this->assertContains('content.edit', $merged);
        $this->assertContains('review.manage', $merged);
        // дубликатов нет
        $this->assertSame($merged, array_values(array_unique($merged)));
    }

    public function testUnknownOrEmptyRootIsSafe(): void
    {
        $missing = $this->dir . '/nope';

        $this->assertSame([], CapabilityRegistry::declared($missing));
        $this->assertSame(['content.edit'], CapabilityRegistry::mergeWithCore(['content.edit'], $missing));
    }
}
