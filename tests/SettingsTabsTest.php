<?php

declare(strict_types=1);

use App\Services\Admin\SettingsTabs;
use PHPUnit\Framework\TestCase;

/** Реестр вкладок настроек: все вкладки разложены по группам без дублей. */
final class SettingsTabsTest extends TestCase
{
    public function testAllTabsAreGroupedOnce(): void
    {
        $all = SettingsTabs::all();

        self::assertCount(18, $all);
        self::assertSame($all, array_unique($all));
        self::assertTrue(SettingsTabs::has('types'));
        self::assertTrue(SettingsTabs::has('languages'));
        self::assertTrue(SettingsTabs::has('analytics'));
        self::assertTrue(SettingsTabs::has('plugins'));
        self::assertTrue(SettingsTabs::has('access'));
        self::assertTrue(SettingsTabs::has('oauth'));
        self::assertFalse(SettingsTabs::has('design'));
        self::assertSame(5, count(SettingsTabs::grouped()));
    }

    public function testNormalizeFallsBackToSite(): void
    {
        self::assertSame('analytics', SettingsTabs::normalize('analytics'));
        self::assertSame('site', SettingsTabs::normalize('unknown'));
        self::assertSame('site', SettingsTabs::normalize(''));
        self::assertSame('settings.tab_analytics', SettingsTabs::labelKey('analytics'));
    }
}
