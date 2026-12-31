<?php

declare(strict_types=1);

use App\Services\Hooks\HookManager;
use App\Services\Plugins\PluginManager;
use PHPUnit\Framework\TestCase;

/**
 * Плагин «Закладки/Читать позже»: манифест, файлы, хуки, маршруты и переводы.
 */
final class BookmarksPluginTest extends TestCase
{
    protected function tearDown(): void
    {
        PluginManager::forgetDiscovered();
    }

    public function testManifestAndFilesAreValid(): void
    {
        $root = dirname(__DIR__) . '/plugins/bookmarks';
        $this->assertDirectoryExists($root);

        $manager = new PluginManager(new HookManager(), SettingsFactory::make(), dirname(__DIR__) . '/plugins');
        $manifest = $manager->manifest('bookmarks');

        $this->assertNotNull($manifest);
        $this->assertTrue($manifest['compatible'], implode('; ', $manager->errors()));
        $this->assertSame('plugin.bookmarks.name', $manifest['name']);
        $this->assertSame('Plugins\\Bookmarks\\Plugin', $manifest['class']);
        $this->assertSame('/bookmarks', $manifest['routes'][0]['prefix'] ?? null);
        $this->assertSame('assets', $manifest['assets']);

        foreach ([
            'plugin.php',
            'routes.php',
            'BookmarkService.php',
            'BookmarkController.php',
            'migrations/Migration_20261224120000_create_user_bookmarks_table.php',
            'migrations/Migration_20261224160000_bookmarks_polymorphic.php',
            'templates/button.twig',
            'templates/account.twig',
            'templates/index.twig',
            'assets/bookmarks.css',
            'assets/bookmarks.js',
            'lang/ru.php',
            'lang/en.php',
            'README.md',
        ] as $file) {
            $this->assertFileExists($root . '/' . $file, $file);
        }
    }

    public function testPluginRegistersHooksAndRoutes(): void
    {
        $root = dirname(__DIR__) . '/plugins/bookmarks';
        $plugin = (string) file_get_contents($root . '/plugin.php');
        $routes = (string) file_get_contents($root . '/routes.php');

        foreach ([
            'Hooks::ENTRY_CARD_AFTER',
            'Hooks::ENTRY_ACTIONS',
            'Hooks::AUTH_ACCOUNT_SECTIONS',
            'Hooks::FILTER_USER_MENU_ITEMS',
            'Hooks::HEAD_END',
            'Hooks::ENTRY_DELETED',
            'PluginAssets::url',
        ] as $needle) {
            $this->assertStringContainsString($needle, $plugin, $needle);
        }

        $this->assertStringContainsString('plugin.bookmarks.index', $routes);
        $this->assertStringContainsString('plugin.bookmarks.toggle', $routes);
    }

    public function testTemplatesAvoidInlineScriptsAndStyles(): void
    {
        $root = dirname(__DIR__) . '/plugins/bookmarks/templates';
        foreach (['button.twig', 'account.twig', 'index.twig'] as $template) {
            $html = (string) file_get_contents($root . '/' . $template);
            $this->assertStringNotContainsString('<style', $html, $template);
            $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/i', $html, $template);
        }

        $button = (string) file_get_contents($root . '/button.twig');
        $this->assertStringContainsString('data-bookmark-form', $button);
        $this->assertStringContainsString('name="csrf"', $button);
    }

    public function testLanguageFilesHaveSameKeys(): void
    {
        $ru = require dirname(__DIR__) . '/plugins/bookmarks/lang/ru.php';
        $en = require dirname(__DIR__) . '/plugins/bookmarks/lang/en.php';

        $this->assertIsArray($ru);
        $this->assertIsArray($en);

        $ruKeys = array_keys($ru);
        sort($ruKeys);
        $enKeys = array_keys($en);
        sort($enKeys);

        $this->assertSame($ruKeys, $enKeys);
        foreach ([$ru, $en] as $locale => $set) {
            foreach ($set as $key => $value) {
                $this->assertIsString($value, (string) $key);
                $this->assertNotSame('', trim($value), (string) $key);
            }
        }
    }
}
