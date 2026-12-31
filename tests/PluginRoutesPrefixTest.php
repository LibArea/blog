<?php

declare(strict_types=1);

use App\Services\Hooks\HookManager;
use App\Services\Plugins\PluginManager;
use PHPUnit\Framework\TestCase;

/**
 * Свой префикс маршрутов плагина: /series вместо /plugin/{slug}.
 * Админский префикс запрещён — иначе плагин открыл бы админский URL без проверки прав.
 */
final class PluginRoutesPrefixTest extends TestCase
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

    private function managerWith(array $manifest): PluginManager
    {
        PluginManager::forgetDiscovered();

        $this->dir = sys_get_temp_dir() . '/gigatool/plugin-prefix-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/probe', 0777, true);
        file_put_contents($this->dir . '/probe/routes.php', '<?php');
        file_put_contents($this->dir . '/probe/plugin.json', json_encode($manifest + ['name' => 'Проба'], JSON_UNESCAPED_UNICODE));

        return new PluginManager(new HookManager(), SettingsFactory::make(), $this->dir);
    }

    private function routes(array|string $routes): array
    {
        return $this->managerWith(['routes' => $routes])->manifest('probe')['routes'];
    }

    public function testCustomPrefixIsKept(): void
    {
        $routes = $this->routes(['file' => 'routes.php', 'prefix' => '/series']);

        $this->assertCount(1, $routes);
        $this->assertSame('/series', $routes[0]['prefix']);
    }

    public function testMissingPrefixFallsBackToPluginPath(): void
    {
        $routes = $this->routes('routes.php');

        $this->assertNull($routes[0]['prefix']);
    }

    public function testAdminPrefixIsRejected(): void
    {
        $routes = $this->routes(['file' => 'routes.php', 'prefix' => '/admin']);

        $this->assertNull($routes[0]['prefix']);
    }

    public function testInvalidCharactersAreRejected(): void
    {
        $routes = $this->routes(['file' => 'routes.php', 'prefix' => '/series!']);

        $this->assertNull($routes[0]['prefix']);
    }

    public function testNestedPrefixIsAllowed(): void
    {
        $routes = $this->routes(['file' => 'routes.php', 'prefix' => '/docs/series']);

        $this->assertSame('/docs/series', $routes[0]['prefix']);
    }

    public function testCorePrefixIsRejected(): void
    {
        foreach (['/category', '/search', '/archive', '/plugin'] as $prefix) {
            $routes = $this->routes(['file' => 'routes.php', 'prefix' => $prefix]);
            $this->assertNull($routes[0]['prefix'], $prefix . ' должен быть зарезервирован');
        }
    }
}
