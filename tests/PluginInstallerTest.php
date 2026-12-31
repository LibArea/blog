<?php

declare(strict_types=1);

use App\Services\Plugins\PluginInstaller;
use PHPUnit\Framework\TestCase;

/**
 * Установка плагина из ZIP: формат архива, безопасность путей и отказы.
 */
final class PluginInstallerTest extends TestCase
{
    private string $base;

    private string $plugins;

    protected function setUp(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('Расширение ZIP недоступно.');
        }

        $this->base = sys_get_temp_dir() . '/plugin-install-' . bin2hex(random_bytes(4));
        $this->plugins = $this->base . '/plugins';

        @mkdir($this->plugins, 0775, true);
        @mkdir($this->base . '/storage/tmp', 0775, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->remove($this->base);
        }
    }

    private function installer(): PluginInstaller
    {
        $settings = SettingsFactory::make();
        $settings->set('plugins.require_signature', '0');

        return new PluginInstaller($this->plugins, $settings);
    }

    public function testInstallsValidPlugin(): void
    {
        $zip = $this->zip([
            'demo/plugin.json' => json_encode(['name' => 'Demo', 'version' => '1.2.0', 'api' => 1], JSON_UNESCAPED_UNICODE),
            'demo/plugin.php' => '<?php // demo',
            'demo/assets/app.js' => 'console.log(1);',
        ]);

        $result = ($this->installer())->install($zip);

        $this->assertSame('ok', $result['status']);
        $this->assertSame('demo', $result['slug']);
        $this->assertSame('1.2.0', $result['version']);
        $this->assertFileExists($this->plugins . '/demo/plugin.json');
        $this->assertFileExists($this->plugins . '/demo/assets/app.js');
    }

    public function testRefusesArchiveWithoutManifest(): void
    {
        $zip = $this->zip(['demo/plugin.php' => '<?php']);

        $result = ($this->installer())->install($zip);

        $this->assertSame('error', $result['status']);
        $this->assertSame('admin.plugin_zip_no_manifest', $result['error']);
    }

    public function testRefusesMultipleRootFolders(): void
    {
        $zip = $this->zip([
            'demo/plugin.json' => '{"name":"Demo"}',
            'other/plugin.json' => '{"name":"Other"}',
        ]);

        $result = ($this->installer())->install($zip);

        $this->assertSame('error', $result['status']);
        $this->assertSame('admin.plugin_zip_no_root', $result['error']);
    }

    public function testRefusesPathTraversal(): void
    {
        $zip = $this->zip([
            'demo/plugin.json' => '{"name":"Demo"}',
            'demo/../../evil.php' => '<?php',
        ]);

        $result = ($this->installer())->install($zip);

        $this->assertSame('error', $result['status']);
        $this->assertSame('admin.plugin_zip_bad', $result['error']);
        $this->assertFileDoesNotExist($this->base . '/evil.php');
    }

    public function testRefusesInvalidSlug(): void
    {
        $zip = $this->zip(['Плагин/plugin.json' => '{"name":"X"}']);

        $result = ($this->installer())->install($zip);

        $this->assertSame('error', $result['status']);
        $this->assertSame('admin.plugin_bad_slug', $result['error']);
    }

    public function testDoesNotOverwriteExistingPlugin(): void
    {
        mkdir($this->plugins . '/demo', 0775, true);
        file_put_contents($this->plugins . '/demo/plugin.json', '{"name":"Old"}');

        $zip = $this->zip(['demo/plugin.json' => '{"name":"New"}']);

        $result = ($this->installer())->install($zip);

        $this->assertSame('error', $result['status']);
        $this->assertSame('admin.plugin_exists', $result['error']);
        $this->assertStringContainsString('Old', (string) file_get_contents($this->plugins . '/demo/plugin.json'));
    }

    public function testRefusesTooNewApi(): void
    {
        $zip = $this->zip(['demo/plugin.json' => '{"name":"Demo","api":99}']);

        $result = ($this->installer())->install($zip);

        $this->assertSame('error', $result['status']);
        $this->assertSame('admin.plugin_requires_unmet', $result['error']);
    }

    public function testRefusesBrokenManifest(): void
    {
        $zip = $this->zip(['demo/plugin.json' => '{broken']);

        $result = ($this->installer())->install($zip);

        $this->assertSame('error', $result['status']);
        $this->assertSame('admin.plugin_manifest_invalid', $result['error']);
    }

    public function testDeletesInstalledPlugin(): void
    {
        $zip = $this->zip(['demo/plugin.json' => '{"name":"Demo"}', 'demo/assets/app.js' => 'x']);
        $installer = $this->installer();
        $this->assertSame('ok', $installer->install($zip)['status']);

        $result = $installer->delete('demo');

        $this->assertSame('ok', $result['status']);
        $this->assertDirectoryDoesNotExist($this->plugins . '/demo');
    }

    public function testDeleteRefusesMissingPlugin(): void
    {
        $result = ($this->installer())->delete('nope');

        $this->assertSame('error', $result['status']);
        $this->assertSame('admin.plugin_not_found', $result['error']);
    }

    public function testDeleteRefusesBadSlug(): void
    {
        $result = ($this->installer())->delete('../plugins');

        $this->assertSame('error', $result['status']);
        $this->assertSame('admin.plugin_bad_slug', $result['error']);
    }

    public function testDeleteKeepsOtherPlugins(): void
    {
        @mkdir($this->plugins . '/keep', 0775, true);
        file_put_contents($this->plugins . '/keep/plugin.json', '{"name":"Keep"}');
        @mkdir($this->plugins . '/drop', 0775, true);
        file_put_contents($this->plugins . '/drop/plugin.json', '{"name":"Drop"}');

        $installer = $this->installer();
        $this->assertSame('ok', $installer->delete('drop')['status']);

        $this->assertDirectoryDoesNotExist($this->plugins . '/drop');
        $this->assertFileExists($this->plugins . '/keep/plugin.json');
    }

    /**
     * @param array<string, string> $files путь => содержимое
     */
    private function zip(array $files): string
    {
        $path = $this->base . '/plugin-' . bin2hex(random_bytes(3)) . '.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path, ZipArchive::CREATE) === true);

        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        return $path;
    }

    private function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }
}
