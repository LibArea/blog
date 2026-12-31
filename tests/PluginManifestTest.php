<?php

declare(strict_types=1);

use App\Services\Hooks\HookManager;
use PHPUnit\Framework\TestCase;
use App\Services\Plugins\PluginManager;

final class PluginManifestTest extends TestCase
{
    private static ?PluginManager $manager = null;

    private function manager(): PluginManager
    {
        return self::$manager ??= new PluginManager(new HookManager(), SettingsFactory::make());
    }

    public function testDiscoversExamplePlugin(): void
    {
        $manifest = $this->manager()->all()['footer-note'] ?? null;

        $this->assertNotNull($manifest);
        $this->assertSame('Plugins\\FooterNote\\Plugin', $manifest['class']);
        $this->assertSame('plugin.php', $manifest['file']);
    }

    public function testDefaultsWhenSectionsMissing(): void
    {
        $manifest = $this->manager()->manifest('footer-note');

        $this->assertSame(PluginManager::API_VERSION, $manifest['api']);
        $this->assertTrue($manifest['compatible']);
        $this->assertNull($manifest['incompatible']);
        $this->assertSame([], $manifest['routes']);
        $this->assertSame('assets', $manifest['assets']);
    }

    public function testSettingsFieldsFromManifest(): void
    {
        $settings = $this->manager()->manifest('footer-note')['settings'];

        $this->assertNotNull($settings);
        $this->assertArrayHasKey('text', $settings['fields']);
        $this->assertSame('text', $settings['fields']['text']['type']);
        $this->assertSame('bool', $settings['fields']['enabled']['type']);
        $this->assertTrue($settings['fields']['enabled']['default']);
    }

    public function testUnknownPluginHasNoManifest(): void
    {
        $this->assertNull($this->manager()->manifest('no-such-plugin'));
    }

    public function testFieldTypesAreWhitelisted(): void
    {
        $this->assertContains('bool', PluginManager::FIELD_TYPES);
        $this->assertNotContains('password', PluginManager::FIELD_TYPES);
    }
}
