<?php

declare(strict_types=1);

use App\Services\Plugins\PluginManager;
use App\Services\Plugins\PluginSemver;
use App\Services\System\Version;
use PHPUnit\Framework\TestCase;

final class PluginSemverTest extends TestCase
{
    public function testCompare(): void
    {
        $this->assertSame(-1, PluginSemver::compare('1.2.0', '1.3.0'));
        $this->assertSame(0, PluginSemver::compare('1.2', '1.2.0'));
        $this->assertSame(1, PluginSemver::compare('2.0.0', '1.9.9'));
        // Суффиксы предрелиза для совместимости не учитываются.
        $this->assertSame(0, PluginSemver::compare('1.0.0-beta', '1.0.0'));
    }

    public function testSatisfiesConstraints(): void
    {
        $this->assertTrue(PluginSemver::satisfies('1.5.0', '^1.2'));
        $this->assertFalse(PluginSemver::satisfies('2.0.0', '^1.2'));
        $this->assertTrue(PluginSemver::satisfies('1.2.9', '~1.2'));
        $this->assertFalse(PluginSemver::satisfies('1.3.0', '~1.2'));
        $this->assertTrue(PluginSemver::satisfies('1.5.0', '>=1.2 <2.0'));
        $this->assertFalse(PluginSemver::satisfies('0.9.0', '>=1.2 <2.0'));
        $this->assertTrue(PluginSemver::satisfies('0.7.0', '>=0.7'));
        $this->assertTrue(PluginSemver::satisfies('9.9.9', '*'));
        $this->assertTrue(PluginSemver::satisfies('1.0.0', ''));
    }

    public function testManifestCompatibility(): void
    {
        $this->assertNull(PluginManager::compatibilityError([]));
        $this->assertNull(PluginManager::compatibilityError(['api' => 1]));
        $this->assertNotNull(PluginManager::compatibilityError(['api' => 2]));

        $this->assertNull(PluginManager::compatibilityError(['requires' => ['api' => '>=1.0 <2.0']]));
        $this->assertNotNull(PluginManager::compatibilityError(['requires' => ['api' => '>=2.0']]));

        $this->assertNull(PluginManager::compatibilityError([
            'requires' => ['app' => '>=' . Version::current()],
        ]));
        $this->assertNotNull(PluginManager::compatibilityError(['requires' => ['app' => '>=99.0']]));

        $this->assertNotNull(PluginManager::compatibilityError(['manifest' => PluginManager::MANIFEST_VERSION + 1]));
    }
}
