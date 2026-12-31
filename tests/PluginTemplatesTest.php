<?php

declare(strict_types=1);

use App\Services\Hooks\HookManager;
use App\Services\Plugins\PluginManager;
use PHPUnit\Framework\TestCase;

/**
 * Шаблоны плагина живут в templates/; путь в манифесте пишется от его корня,
 * а плагин без папки templates продолжает работать «по-старому».
 */
final class PluginTemplatesTest extends TestCase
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
                if (is_dir($item)) {
                    @rmdir($item);
                } else {
                    @unlink($item);
                }
            }
            @rmdir($this->dir);
        }
    }

    /**
     * @param array<string, array{manifest: array<string, mixed>, templates?: bool}> $plugins
     */
    private function managerWith(array $plugins): PluginManager
    {
        PluginManager::forgetDiscovered();

        $this->dir = sys_get_temp_dir() . '/gigatool/plugin-templates-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);

        foreach ($plugins as $slug => $spec) {
            $path = $this->dir . '/' . $slug;
            mkdir($path);
            file_put_contents($path . '/plugin.json', json_encode($spec['manifest'], JSON_UNESCAPED_UNICODE));

            if (($spec['templates'] ?? false) === true) {
                mkdir($path . '/templates');
                file_put_contents($path . '/templates/settings.twig', '{{ plugin.name }}');
            }

            if (($spec['root_template'] ?? false) === true) {
                file_put_contents($path . '/settings.twig', '{{ plugin.name }}');
            }
        }

        return new PluginManager(new HookManager(), SettingsFactory::make(), $this->dir);
    }

    public function testTemplateInTemplatesFolderIsAccepted(): void
    {
        $manager = $this->managerWith([
            'portfolio' => [
                'manifest' => [
                    'name' => 'Портфолио',
                    'settings' => ['template' => 'settings.twig', 'fields' => []],
                ],
                'templates' => true,
            ],
        ]);

        $this->assertSame('settings.twig', $manager->manifest('portfolio')['settings']['template']);
    }

    public function testTemplatesPrefixIsStripped(): void
    {
        $manager = $this->managerWith([
            'portfolio' => [
                'manifest' => [
                    'name' => 'Портфолио',
                    'settings' => ['template' => 'templates/settings.twig', 'fields' => []],
                ],
                'templates' => true,
            ],
        ]);

        $this->assertSame('settings.twig', $manager->manifest('portfolio')['settings']['template']);
    }

    public function testTemplateInPluginRootStillWorks(): void
    {
        $manager = $this->managerWith([
            'legacy' => [
                'manifest' => [
                    'name' => 'Старый',
                    'settings' => ['template' => 'settings.twig', 'fields' => []],
                ],
                'root_template' => true,
            ],
        ]);

        $this->assertSame('settings.twig', $manager->manifest('legacy')['settings']['template']);
    }

    public function testMissingTemplateIsDropped(): void
    {
        $manager = $this->managerWith([
            'broken' => [
                'manifest' => [
                    'name' => 'Битый',
                    'settings' => ['template' => 'nope.twig', 'fields' => []],
                ],
            ],
        ]);

        $this->assertNull($manager->manifest('broken')['settings']['template'] ?? null);
    }

    public function testManifestWithoutTemplateStaysNull(): void
    {
        $manager = $this->managerWith([
            'plain' => [
                'manifest' => ['name' => 'Простой', 'settings' => ['fields' => []]],
            ],
        ]);

        $this->assertNull($manager->manifest('plain')['settings']['template'] ?? null);
    }
}
