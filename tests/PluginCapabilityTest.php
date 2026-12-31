<?php

declare(strict_types=1);

use App\Services\Hooks\HookManager;
use App\Services\Plugins\PluginManager;
use PHPUnit\Framework\TestCase;

/**
 * Право плагина: админ-страница и пункт меню закрыты capability из манифеста.
 * По умолчанию — plugin.manage, как раздел «Плагины».
 */
final class PluginCapabilityTest extends TestCase
{
    private string $dir = '';

    protected function tearDown(): void
    {
        PluginManager::forgetDiscovered();
        if ($this->dir !== '' && is_dir($this->dir)) {
            foreach (glob($this->dir . '/*/*') ?: [] as $item) {
                @unlink($item);
            }
            foreach (glob($this->dir . '/*') ?: [] as $item) {
                is_dir($item) ? @rmdir($item) : @unlink($item);
            }
            @rmdir($this->dir);
        }
    }

    private function manifest(array $extra): array
    {
        PluginManager::forgetDiscovered();

        $this->dir = sys_get_temp_dir() . '/gigatool/plugin-cap-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/probe', 0777, true);
        file_put_contents(
            $this->dir . '/probe/plugin.json',
            json_encode($extra + ['name' => 'Проба'], JSON_UNESCAPED_UNICODE)
        );

        return (new PluginManager(new HookManager(), SettingsFactory::make(), $this->dir))->manifest('probe');
    }

    public function testDefaultCapabilityIsPluginManage(): void
    {
        $this->assertSame('plugin.manage', $this->manifest([])['capability']);
    }

    public function testDeclaredCapabilityIsKept(): void
    {
        $this->assertSame('settings.manage', $this->manifest(['capability' => 'settings.manage'])['capability']);
    }

    public function testUnknownCapabilityFallsBackToDefault(): void
    {
        $this->assertSame('plugin.manage', $this->manifest(['capability' => 'site.everything'])['capability']);
    }

    public function testMalformedCapabilityFallsBackToDefault(): void
    {
        $this->assertSame('plugin.manage', $this->manifest(['capability' => 'admin'])['capability']);
    }
}
