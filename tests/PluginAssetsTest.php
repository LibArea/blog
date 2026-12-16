<?php

declare(strict_types=1);

use App\Services\Plugins\PluginAssets;
use PHPUnit\Framework\TestCase;

/**
 * Безопасное разрешение вложенных ассетов плагина.
 */
final class PluginAssetsTest extends TestCase
{
    private string $dir = '';

    protected function tearDown(): void
    {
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

    public function testParsePathAcceptsNestedFiles(): void
    {
        $this->assertSame(['js', 'modules', 'app.js'], PluginAssets::parsePath('js/modules/app.js'));
        $this->assertSame(['fonts', 'inter', 'regular.woff2'], PluginAssets::parsePath('/fonts/inter/regular.woff2'));
        $this->assertSame(['app.js'], PluginAssets::parsePath('app.js'));
    }

    public function testParsePathRejectsTraversalAndUnsafeSegments(): void
    {
        foreach ([
            '',
            '/',
            '../secret.js',
            'js/../../secret.js',
            'js/./app.js',
            'js//app.js',
            'js/',
            '.hidden/app.js',
            'js/app.js ',
            'js/app<script>.js',
            'a/b/c/d/e/f/too-deep.js',
        ] as $path) {
            $this->assertNull(PluginAssets::parsePath($path), $path);
        }
    }

    public function testResolveAndUrlForNestedAsset(): void
    {
        $this->dir = sys_get_temp_dir() . '/plugin-assets-' . bin2hex(random_bytes(4));
        $pluginDir = $this->dir . '/plugin';
        $assetsDir = $pluginDir . '/assets';
        @mkdir($assetsDir . '/js/modules', 0775, true);
        file_put_contents($assetsDir . '/js/modules/app.js', "export const ok = true;\n");
        $manifest = ['dir' => $pluginDir, 'assets' => 'assets'];

        $file = PluginAssets::resolve($manifest, 'js/modules/app.js');
        $this->assertNotNull($file);
        $this->assertSame(realpath($assetsDir . '/js/modules/app.js'), $file);

        $this->assertNull(PluginAssets::resolve($manifest, '../plugin.json'));
        $this->assertNull(PluginAssets::resolve($manifest, 'js/missing.js'));

        $url = PluginAssets::url('frontend-posts', 'js/modules/app.js', $manifest);
        $this->assertStringStartsWith('/plugin/frontend-posts/assets/js/modules/app.js?v=', $url);
        $this->assertStringNotContainsString('%2F', $url);
        $this->assertSame('', PluginAssets::url('frontend-posts', '../secret.js', $manifest));
    }
}
