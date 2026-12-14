<?php

declare(strict_types=1);

use App\Services\Plugins\PluginSignature;
use PHPUnit\Framework\TestCase;

final class PluginSignatureTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mts-sign-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);

        file_put_contents($this->dir . '/plugin.json', '{"name":"Demo"}');
        file_put_contents($this->dir . '/plugin.php', '<?php echo 1;');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->dir);
    }

    public function testSignAndVerify(): void
    {
        $pair = PluginSignature::generateKeyPair(2048);
        $keyId = PluginSignature::fingerprint($pair['public']);

        $this->assertNotSame('', $keyId);

        $result = PluginSignature::sign($this->dir, $pair['private']);
        $this->assertSame($keyId, $result['key_id']);
        $this->assertFileExists($this->dir . '/' . PluginSignature::FILE);

        $verify = PluginSignature::verify($this->dir, [$keyId => $pair['public']]);
        $this->assertSame('ok', $verify['status']);

        // Любое изменение файла после подписи ломает проверку.
        file_put_contents($this->dir . '/plugin.php', '<?php echo 2;');
        $this->assertSame('bad', PluginSignature::verify($this->dir, [$keyId => $pair['public']])['status']);
    }

    public function testUnsignedAndUnknownKey(): void
    {
        $this->assertSame('unsigned', PluginSignature::verify($this->dir, [])['status']);

        $pair = PluginSignature::generateKeyPair(2048);
        PluginSignature::sign($this->dir, $pair['private']);

        $this->assertSame('unknown_key', PluginSignature::verify($this->dir, [])['status']);
    }

    public function testTamperedSignatureFile(): void
    {
        $pair = PluginSignature::generateKeyPair(2048);
        $keyId = PluginSignature::fingerprint($pair['public']);
        PluginSignature::sign($this->dir, $pair['private']);

        $payload = json_decode((string) file_get_contents($this->dir . '/' . PluginSignature::FILE), true);
        $payload['signature'] = base64_encode(random_bytes(64));
        file_put_contents($this->dir . '/' . PluginSignature::FILE, json_encode($payload));

        $this->assertSame('bad', PluginSignature::verify($this->dir, [$keyId => $pair['public']])['status']);
    }
}
