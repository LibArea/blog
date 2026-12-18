<?php

declare(strict_types=1);

use App\Services\Hooks\Hooks;
use App\Services\Plugins\PluginManager;
use App\Services\Plugins\PluginSemver;
use PHPUnit\Framework\TestCase;

/**
 * Контракт стабильного plugin API: версия API, правила совместимости
 * манифеста и соответствие задокументированных хуков константам Hooks.
 */
final class PluginApiContractTest extends TestCase
{
    public function testApiVersionIsStableSemver(): void
    {
        $parsed = PluginSemver::parse(PluginManager::API_VERSION);

        $this->assertNotNull($parsed, 'API_VERSION должен быть semver');
        $this->assertSame(1, $parsed[0], 'ломающие изменения plugin API — только в major 2.0');
        $this->assertSame(1, PluginManager::MANIFEST_VERSION);
    }

    public function testCompatibilityRules(): void
    {
        $this->assertNull(PluginManager::compatibilityError([]));
        $this->assertNull(PluginManager::compatibilityError(['requires' => ['api' => '^1.0']]));
        $this->assertNull(PluginManager::compatibilityError(['requires' => ['api' => '>=1.0 <2.0']]));
        $this->assertNull(PluginManager::compatibilityError(['api' => 1]));
        $this->assertNull(PluginManager::compatibilityError(['requires' => ['app' => '>=0.8']]));

        $this->assertNotNull(
            PluginManager::compatibilityError(['manifest' => PluginManager::MANIFEST_VERSION + 1]),
            'манифест новее понимаемой схемы отклоняется'
        );
        $this->assertNotNull(
            PluginManager::compatibilityError(['requires' => ['api' => '>=2.0 <3.0']]),
            'несовместимый major API отклоняется'
        );
        $this->assertNotNull(
            PluginManager::compatibilityError(['api' => 2]),
            'устаревшее поле api=2 несовместимо с ядром 1.x'
        );
        $this->assertNotNull(
            PluginManager::compatibilityError(['requires' => ['app' => '>=99.0']]),
            'слишком новая версия приложения отклоняется'
        );
    }

    public function testDocumentedHooksExistInHooksClass(): void
    {
        $doc = file_get_contents(dirname(__DIR__) . '/docs/plugins.md');
        $this->assertIsString($doc);

        $start = strpos($doc, '## Точки расширения');
        $this->assertNotFalse($start, 'в docs/plugins.md нет раздела «Точки расширения»');

        $end = strpos($doc, "\n## ", (int) $start + 1);
        $section = $end === false
            ? substr($doc, (int) $start)
            : substr($doc, (int) $start, $end - (int) $start);

        preg_match_all('/^\|\s*`([a-z0-9_.]+)`\s*\|/m', $section, $matches);
        $documented = array_values(array_unique($matches[1]));

        $hooks = array_values(array_filter(
            (new ReflectionClass(Hooks::class))->getConstants(),
            static fn (mixed $value): bool => is_string($value) && $value !== Hooks::SHORTCODE_PREFIX
        ));

        $this->assertGreaterThanOrEqual(20, $documented, 'в docs/plugins.md должен быть список хуков');

        foreach ($documented as $hook) {
            $this->assertContains(
                $hook,
                $hooks,
                'хук ' . $hook . ' из docs/plugins.md должен быть константой Hooks'
            );
        }
    }
}
