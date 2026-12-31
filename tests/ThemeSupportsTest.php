<?php

declare(strict_types=1);

use App\Services\Themes\ThemeManager;
use PHPUnit\Framework\TestCase;

/**
 * Возможности темы: какие настройки оформления ей небезразличны.
 *
 * Админка показывает только поддерживаемые поля, шаблон — только то,
 * что тема умеет. Тест фиксирует объявления трёх встроенных тем.
 */
final class ThemeSupportsTest extends TestCase
{
    protected function setUp(): void
    {
        ThemeManager::flushCache();
    }

    private function themes(): ThemeManager
    {
        return new ThemeManager(SettingsFactory::make());
    }

    public function testDefaultThemeHasNoSidebar(): void
    {
        $theme = $this->themes();

        $this->assertFalse($theme->supports('default', 'sidebar'));
        $this->assertTrue($theme->supports('default', 'masthead'));
        $this->assertTrue($theme->supports('default', 'font'));
        $this->assertTrue($theme->supports('default', 'width'));
        $this->assertTrue($theme->supports('default', 'header'));
    }

    public function testHabraSupportsSidebarButNotTypography(): void
    {
        $theme = $this->themes();

        $this->assertTrue($theme->supports('habra', 'sidebar'));
        $this->assertFalse($theme->supports('habra', 'font'));
        $this->assertFalse($theme->supports('habra', 'width'));
        $this->assertFalse($theme->supports('habra', 'header'));
        $this->assertTrue($theme->supports('habra', 'cover'));
    }

    public function testJournalSupportsSidebar(): void
    {
        $theme = $this->themes();

        $this->assertTrue($theme->supports('journal', 'sidebar'));
        $this->assertFalse($theme->supports('journal', 'header'));
        $this->assertTrue($theme->supports('journal', 'progress'));
    }

    public function testUnknownFeatureIsNeverSupported(): void
    {
        $this->assertFalse($this->themes()->supports('habra', 'widgets'));
        $this->assertFalse($this->themes()->supports('missing', 'sidebar'));
    }

    public function testSupportsMapFillsDefaultsForUndeclaredKeys(): void
    {
        $map = $this->themes()->supportsMap('default');

        $this->assertArrayHasKey('sidebar', $map);
        $this->assertArrayHasKey('accent', $map);
        $this->assertFalse($map['sidebar']);
    }
}
