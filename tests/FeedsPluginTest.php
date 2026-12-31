<?php

declare(strict_types=1);

use App\Bootstrap\ContainerFactory;
use App\Bootstrap\ContainerInterface;
use App\Models\Db;
use App\Models\EntryFeedQuery;
use App\Services\Feed\FeedQuery;
use App\Services\Feed\FeedRegistry;
use App\Services\Feed\FeedVisibility;
use App\Services\Hooks\HookManager;
use App\Services\Hooks\Hooks;
use App\Services\Plugins\AbstractPlugin;
use App\Services\Plugins\PluginManager;
use App\Services\Security\Gate;
use PHPUnit\Framework\TestCase;

/**
 * Плагин «Ленты и подписки»: манифест, порядок лент и лента по умолчанию.
 */
final class FeedsPluginTest extends TestCase
{
    private function registry(): FeedRegistry
    {
        $registry = ContainerFactory::getSingleton(FeedRegistry::class);
        if (!$registry instanceof FeedRegistry) {
            throw new \RuntimeException('FeedRegistry is not available');
        }

        return $registry;
    }

    private function feedVisibility(): FeedVisibility
    {
        $visibility = ContainerFactory::getSingleton(FeedVisibility::class);
        if (!$visibility instanceof FeedVisibility) {
            throw new \RuntimeException('FeedVisibility is not available');
        }

        return $visibility;
    }

    private function feedQuery(): FeedQuery
    {
        return new FeedQuery(new EntryFeedQuery(Db::adapter()));
    }

    private function gate(): Gate
    {
        $gate = ContainerFactory::getSingleton(Gate::class);
        if (!$gate instanceof Gate) {
            throw new \RuntimeException('Gate is not available');
        }

        return $gate;
    }

    private function pluginContainer(): ContainerInterface
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('feedRegistry')->willReturn($this->registry());
        $container->method('gate')->willReturn($this->gate());

        return $container;
    }

    protected function tearDown(): void
    {
        PluginManager::forgetDiscovered();
        $this->registry()->reset();
    }

    public function testManifestAndFilesAreValid(): void
    {
        $root = dirname(__DIR__) . '/plugins/feeds';
        $this->assertDirectoryExists($root);

        $manager = new PluginManager(new HookManager(), SettingsFactory::make(), dirname(__DIR__) . '/plugins');
        $manifest = $manager->manifest('feeds');

        $this->assertNotNull($manifest);
        $this->assertTrue($manifest['compatible'], implode('; ', $manager->errors()));
        $this->assertSame('plugin.feeds.name', $manifest['name']);
        $this->assertSame('Plugins\\Feeds\\Plugin', $manifest['class']);
        $this->assertSame('/feeds', $manifest['routes'][0]['prefix'] ?? null);
        $this->assertArrayHasKey('my_feed_enabled', $manifest['settings']['fields']);
        $this->assertArrayHasKey('popular_enabled', $manifest['settings']['fields']);

        foreach ([
            'plugin.php',
            'routes.php',
            'SubscribeController.php',
            'SubscriptionService.php',
            'UserContentController.php',
            'MyFeed.php',
            'PopularFeed.php',
            'templates/feeds.twig',
            'templates/my-feed-empty.twig',
            'templates/my-posts.twig',
            'templates/stats.twig',
            'templates/notice.twig',
            'assets/feeds.css',
        ] as $file) {
            $this->assertFileExists($root . '/' . $file);
        }
        $this->assertSame('assets', $manifest['assets']);
        $plugin = (string) file_get_contents($root . '/plugin.php');
        $routes = (string) file_get_contents($root . '/routes.php');
        $this->assertStringContainsString('Hooks::LISTING_EMPTY', $plugin);
        $this->assertStringContainsString('Hooks::FILTER_USER_MENU_ITEMS', $plugin);
        $this->assertStringContainsString('Hooks::AUTH_ACCOUNT_SECTIONS', $plugin);
        $this->assertStringContainsString('Hooks::HEAD_END', $plugin);
        $this->assertStringContainsString('PluginAssets::url', $plugin);

        foreach (['feeds.twig', 'my-feed-empty.twig'] as $template) {
            $html = (string) file_get_contents($root . '/templates/' . $template);
            $this->assertStringNotContainsString('<style', $html, $template);
        }
        $this->assertStringContainsString('plugin.feeds.posts', $routes);
        $this->assertStringContainsString('plugin.feeds.stats', $routes);
        $this->assertStringContainsString('plugin.feeds.subscribe', $routes);
        $this->assertStringContainsString('plugin.feeds.unsubscribe', $routes);

        $stats = (string) file_get_contents($root . '/templates/stats.twig');
        $this->assertStringContainsString('class="head"', $stats);
        $this->assertStringContainsString('class="head__text"', $stats);
        $this->assertStringContainsString('class="title"', $stats);
        $this->assertStringContainsString('class="intro"', $stats);
        $this->assertStringContainsString('class="head__actions"', $stats);
        $this->assertStringContainsString('stats-cards', $stats);
        $this->assertStringContainsString('stats-card', $stats);
        $this->assertStringContainsString('stats-table', $stats);
        $this->assertStringNotContainsString('h-stats', $stats);
        $this->assertStringNotContainsString('fp-', $stats);

        $myPosts = (string) file_get_contents($root . '/templates/my-posts.twig');
        $this->assertStringContainsString('class="head"', $myPosts);
        $this->assertStringContainsString('class="head__text"', $myPosts);
        $this->assertStringContainsString('class="title"', $myPosts);
        $this->assertStringContainsString('class="intro"', $myPosts);
        $this->assertStringContainsString('class="head__actions"', $myPosts);
        $this->assertStringContainsString('btn btn--primary', $myPosts);
        $this->assertStringContainsString('stats-table', $myPosts);
        $this->assertStringContainsString('stats-pager', $myPosts);
        $this->assertStringNotContainsString('class="page-pager"', $myPosts);
        $this->assertStringNotContainsString('class="item-list"', $myPosts);
    }

    public function testUserMenuItemsAreAddedByFeedsOnlyForPublishers(): void
    {
        $root = dirname(__DIR__) . '/plugins/feeds';
        require_once $root . '/plugin.php';

        $plugin = new Plugins\Feeds\Plugin(new HookManager(), $this->pluginContainer());
        $base = [['label' => 'Профиль', 'url' => '/account']];
        $GLOBALS['routeMap']['get']['plugin.feeds.posts'] = '/feeds/my-posts';
        $GLOBALS['routeMap']['get']['plugin.feeds.stats'] = '/feeds/stats';

        try {
            $admin = ['id' => 1, 'role' => 'admin', 'username' => 'admin', 'is_active' => 1, 'deleted_at' => null];
            $items = $plugin->userMenuItems($base, $admin);
            $this->assertCount(3, $items);
            $this->assertSame('/feeds/my-posts', $items[1]['url']);
            $this->assertSame('/feeds/stats', $items[2]['url']);
            $this->assertSame('Мои записи', $items[1]['label']);
            $this->assertSame('Статистика', $items[2]['label']);

            $user = ['id' => 2, 'role' => 'user', 'username' => 'reader', 'is_active' => 1, 'deleted_at' => null];
            $this->assertSame($base, $plugin->userMenuItems($base, $user));
            $this->assertSame($base, $plugin->userMenuItems($base, null));
        } finally {
            unset(
                $GLOBALS['routeMap']['get']['plugin.feeds.posts'],
                $GLOBALS['routeMap']['get']['plugin.feeds.stats']
            );
        }
    }

    public function testMyFeedIsFirstAndDefaultForAuthenticatedViewer(): void
    {
        $root = dirname(__DIR__) . '/plugins/feeds';
        require_once $root . '/MyFeed.php';
        require_once $root . '/PopularFeed.php';
        require_once $root . '/plugin.php';

        $this->registry()->reset();
        $myFeed = new Plugins\Feeds\MyFeed($this->feedVisibility(), $this->feedQuery());
        $this->registry()->register($myFeed);
        $this->registry()->register(new Plugins\Feeds\PopularFeed($this->feedVisibility(), $this->feedQuery()));

        $this->assertSame(['my', 'latest', 'popular'], array_keys($this->registry()->all()));
        $this->assertFalse($myFeed->isAvailableFor(null));
        $this->assertFalse($myFeed->isAvailableFor(['id' => 0]));
        $this->assertTrue($myFeed->isAvailableFor(['id' => 7]));

        $plugin = new Plugins\Feeds\Plugin(new HookManager(), $this->pluginContainer());
        $this->assertInstanceOf(AbstractPlugin::class, $plugin);
        $this->assertSame('my', $plugin->defaultFeed('latest', ['id' => 7]));
        $this->assertSame('latest', $plugin->defaultFeed('latest', null));
        $this->assertSame('latest', $plugin->defaultFeed('latest', ['id' => 0]));

        $this->registry()->reset();
        $this->assertSame('latest', $plugin->defaultFeed('latest', ['id' => 7]));
    }
}
