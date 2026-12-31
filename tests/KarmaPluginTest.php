<?php

declare(strict_types=1);

use App\Bootstrap\ContainerFactory;
use App\Bootstrap\ContainerInterface;
use App\Models\Db;
use App\Models\EntryQuery;
use App\Services\Feed\FeedRegistry;
use App\Services\Hooks\HookManager;
use App\Services\Hooks\Hooks;
use App\Services\Plugins\AbstractPlugin;
use App\Services\Plugins\PluginManager;
use PHPUnit\Framework\TestCase;

final class KarmaPluginTest extends TestCase
{
    private function registry(): FeedRegistry
    {
        $registry = ContainerFactory::getSingleton(FeedRegistry::class);
        if (!$registry instanceof FeedRegistry) {
            throw new \RuntimeException('FeedRegistry is not available');
        }

        return $registry;
    }

    private function pluginContainer(): ContainerInterface
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('feedRegistry')->willReturn($this->registry());
        $container->method('entryQuery')->willReturn(new EntryQuery(Db::adapter()));

        return $container;
    }

    protected function tearDown(): void
    {
        PluginManager::forgetDiscovered();
        $this->registry()->reset();
    }

    public function testManifestIsValid(): void
    {
        $manager = new PluginManager(new HookManager(), SettingsFactory::make(), dirname(__DIR__) . '/plugins');
        $manifest = $manager->manifest('karma');

        $this->assertNotNull($manifest);
        $this->assertTrue($manifest['compatible'], implode('; ', $manager->errors()));
        $this->assertSame('plugin.karma.name', $manifest['name']);
        $this->assertSame('Plugins\\Karma\\Plugin', $manifest['class']);

        foreach (['show_card', 'show_profile', 'show_header', 'weight'] as $field) {
            $this->assertArrayHasKey($field, $manifest['settings']['fields']);
        }

        $this->assertSame(1, $manifest['settings']['fields']['weight']['min']);
        $this->assertSame(100, $manifest['settings']['fields']['weight']['max']);
    }

    public function testPluginRegistersHooksAndFeed(): void
    {
        $root = dirname(__DIR__) . '/plugins/karma';
        require_once $root . '/KarmaService.php';
        require_once $root . '/KarmaFeed.php';
        require_once $root . '/plugin.php';

        $hooks = new HookManager();
        $plugin = new Plugins\Karma\Plugin($hooks, $this->pluginContainer());
        $plugin->setMeta(['slug' => 'karma']);
        $plugin->register();

        $this->assertInstanceOf(AbstractPlugin::class, $plugin);
        $this->assertTrue($hooks->hasAction(Hooks::REACTION_TOGGLED));
        $this->assertTrue($hooks->hasAction(Hooks::HEAD_END));
        $this->assertTrue($hooks->hasAction(Hooks::ENTRY_CARD_AFTER));
        $this->assertTrue($hooks->hasAction(Hooks::AUTHOR_PROFILE_CARD));
        $this->assertTrue($hooks->hasAction(Hooks::HEADER_ACTIONS));
        $this->assertInstanceOf(Plugins\Karma\KarmaFeed::class, $this->registry()->get('karma'));
        $this->assertSame('plugin.karma.feed_label', $this->registry()->get('karma')?->label());
    }

    public function testDeltaMath(): void
    {
        $this->assertSame(1, Plugins\Karma\KarmaService::delta('added', true, 1));
        $this->assertSame(3, Plugins\Karma\KarmaService::delta('added', true, 3));
        $this->assertSame(-2, Plugins\Karma\KarmaService::delta('removed', false, 2));
        $this->assertSame(0, Plugins\Karma\KarmaService::delta('changed', true, 5));
        $this->assertSame(1, Plugins\Karma\KarmaService::delta('added', true, 0));
    }

    public function testTranslationsHaveSameKeys(): void
    {
        $base = dirname(__DIR__) . '/plugins/karma/lang';
        $ru = require $base . '/ru.php';
        $en = require $base . '/en.php';

        $this->assertIsArray($ru);
        $this->assertIsArray($en);

        foreach ([$ru, $en] as $data) {
            foreach ($data as $key => $value) {
                $this->assertIsString($key);
                $this->assertIsString($value);
                $this->assertNotSame('', trim($value), (string) $key);
            }
        }

        $ruKeys = array_keys($ru);
        $enKeys = array_keys($en);
        sort($ruKeys);
        sort($enKeys);

        $this->assertSame($ruKeys, $enKeys);
    }

    public function testMigrationCreatesAndDropsTables(): void
    {
        $file = dirname(__DIR__) . '/plugins/karma/migrations/Migration_20261216120000_create_karma_tables.php';
        $this->assertFileExists($file);

        $source = (string) file_get_contents($file);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `karma_log`', $source);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `user_karma`', $source);
        $this->assertStringContainsString('DROP TABLE IF EXISTS `user_karma`', $source);
        $this->assertStringContainsString('DROP TABLE IF EXISTS `karma_log`', $source);
    }
}
