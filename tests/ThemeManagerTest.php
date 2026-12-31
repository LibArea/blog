<?php

declare(strict_types=1);

use App\Services\Themes\ThemeManager;
use PHPUnit\Framework\TestCase;

final class ThemeManagerTest extends TestCase
{
    private ThemeManager $themes;

    protected function setUp(): void
    {
        ThemeManager::flushCache();
        $this->themes = new ThemeManager(SettingsFactory::make());
    }

    public function testInstalledThemesHaveValidManifests(): void
    {
        $themes = $this->themes->themes();

        foreach (['default', 'journal', 'habra'] as $slug) {
            $this->assertArrayHasKey($slug, $themes);
            $this->assertSame([], $themes[$slug]['errors'], "$slug: " . implode(', ', $themes[$slug]['errors']));
            $this->assertNotSame('', $themes[$slug]['name']);
            $this->assertNotSame('', $themes[$slug]['version']);
        }
    }

    public function testThemeExistsOnlyWithValidManifest(): void
    {
        $this->assertTrue($this->themes->exists('default'));
        $this->assertTrue($this->themes->exists('journal'));
        $this->assertFalse($this->themes->exists('no-such-theme'));
    }

    public function testChainEndsWithBaseTheme(): void
    {
        $this->assertSame(['journal', 'default'], $this->themes->chain('journal'));
        $this->assertContains('default', $this->themes->chain('habra'));
    }

    public function testThemeTokensAreParsedAndInherited(): void
    {
        $tokens = $this->themes->tokens('journal');

        $this->assertArrayHasKey('accent', $tokens);
        $this->assertMatchesRegularExpression('/^#[0-9a-fA-F]{6}$/', $tokens['accent']);
        $this->assertArrayHasKey('radius', $tokens);
    }

    public function testTokensRejectDangerousValues(): void
    {
        $theme = $this->themes->themes()['default'];
        $this->assertArrayNotHasKey('evil', $theme['tokens']);
    }
}
