<?php

declare(strict_types=1);

use App\Services\Plugins\PluginLock;
use PHPUnit\Framework\TestCase;

final class PluginLockTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mts-lock-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/storage', 0775, true);
        mkdir($this->root . '/plugins/demo', 0775, true);

        file_put_contents($this->root . '/plugins/demo/plugin.php', '<?php echo 1;');
        file_put_contents($this->root . '/plugins/demo/plugin.json', '{"name":"Demo"}');
    }

    protected function tearDown(): void
    {
        foreach (['/plugins/demo/plugin.php', '/plugins/demo/plugin.json', '/storage/' . PluginLock::FILE] as $file) {
            @unlink($this->root . $file);
        }

        @rmdir($this->root . '/plugins/demo');
        @rmdir($this->root . '/plugins');
        @rmdir($this->root . '/storage');
        @rmdir($this->root);
    }

    public function testSnapshotAndVerify(): void
    {
        $dir = $this->root . '/plugins/demo';

        PluginLock::snapshot($this->root, 'demo', $dir, '1.0.0');

        $result = PluginLock::verify($this->root, 'demo', $dir);
        $this->assertTrue($result['known']);
        $this->assertTrue($result['ok']);

        file_put_contents($dir . '/plugin.php', '<?php echo 2;');
        $changed = PluginLock::verify($this->root, 'demo', $dir);
        $this->assertFalse($changed['ok']);
        $this->assertContains('plugin.php', $changed['changed']);

        file_put_contents($dir . '/extra.js', 'console.log(1)');
        $extra = PluginLock::verify($this->root, 'demo', $dir);
        $this->assertContains('extra.js', $extra['extra']);

        @unlink($dir . '/plugin.json');
        $missing = PluginLock::verify($this->root, 'demo', $dir);
        $this->assertContains('plugin.json', $missing['missing']);
    }

    public function testUnknownPluginAndForget(): void
    {
        $dir = $this->root . '/plugins/demo';

        PluginLock::snapshot($this->root, 'demo', $dir, '1.0.0');
        PluginLock::forget($this->root, 'demo');

        $this->assertFalse(PluginLock::verify($this->root, 'demo', $dir)['known']);
    }
}
