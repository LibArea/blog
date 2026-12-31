<?php

declare(strict_types=1);

use App\Services\Hooks\HookManager;
use App\Services\Plugins\PluginManager;
use PHPUnit\Framework\TestCase;

/**
 * Пункты админ-меню из манифеста плагина: одиночный объект и список,
 * проверка label и внутреннего адреса.
 */
final class PluginAdminMenuTest extends TestCase
{
    private string $dir = '';

    protected function tearDown(): void
    {
        PluginManager::forgetDiscovered();
        if ($this->dir !== '' && is_dir($this->dir)) {
            foreach (glob($this->dir . '/*') ?: [] as $item) {
                @unlink($item);
            }
            @rmdir($this->dir);
        }
    }

    private function managerWith(array $plugins): PluginManager
    {
        PluginManager::forgetDiscovered();

        $this->dir = sys_get_temp_dir() . '/gigatool/plugin-menu-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);

        foreach ($plugins as $slug => $manifest) {
            $path = $this->dir . '/' . $slug;
            mkdir($path);
            file_put_contents($path . '/plugin.json', json_encode($manifest, JSON_UNESCAPED_UNICODE));
        }

        return new PluginManager(new HookManager(), SettingsFactory::make(), $this->dir);
    }

    public function testSingleMenuEntryIsNormalized(): void
    {
        $manager = $this->managerWith([
            'portfolio' => [
                'name' => 'Портфолио',
                'admin_menu' => ['label' => 'Портфолио', 'url' => '/admin/portfolio', 'icon' => 'briefcase'],
            ],
        ]);

        $this->assertSame(
            [['label' => 'Портфолио', 'url' => '/admin/portfolio', 'icon' => 'briefcase', 'capability' => null]],
            $manager->manifest('portfolio')['admin_menu']
        );
    }

    public function testListKeepsOrder(): void
    {
        $manager = $this->managerWith([
            'shop' => [
                'name' => 'Магазин',
                'admin_menu' => [
                    ['label' => 'Заказы', 'url' => '/admin/shop/orders'],
                    ['label' => 'Товары', 'url' => '/admin/shop/products', 'icon' => 'box'],
                ],
            ],
        ]);

        $menu = $manager->manifest('shop')['admin_menu'];

        $this->assertCount(2, $menu);
        $this->assertSame('Заказы', $menu[0]['label']);
        $this->assertSame('box', $menu[1]['icon']);
    }

    public function testExternalAndProtocolUrlsAreRejected(): void
    {
        $manager = $this->managerWith([
            'bad' => [
                'name' => 'Плохой',
                'admin_menu' => [
                    ['label' => 'Снаружи', 'url' => '//evil.example/admin'],
                    ['label' => 'Скрипт', 'url' => 'javascript:alert(1)'],
                    ['label' => 'Норм', 'url' => '/admin/ok'],
                ],
            ],
        ]);

        $menu = $manager->manifest('bad')['admin_menu'];

        $this->assertCount(1, $menu);
        $this->assertSame('/admin/ok', $menu[0]['url']);
    }

    public function testEntryWithoutLabelIsSkipped(): void
    {
        $manager = $this->managerWith([
            'quiet' => [
                'name' => 'Без подписи',
                'admin_menu' => ['url' => '/admin/quiet'],
            ],
        ]);

        $this->assertSame([], $manager->manifest('quiet')['admin_menu']);
    }

    public function testPluginWithoutMenuHasEmptySection(): void
    {
        $manager = $this->managerWith([
            'plain' => ['name' => 'Простой'],
        ]);

        $this->assertSame([], $manager->manifest('plain')['admin_menu']);
    }
}
