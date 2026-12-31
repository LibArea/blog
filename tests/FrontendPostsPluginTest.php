<?php

declare(strict_types=1);

use App\Services\Hooks\HookManager;
use App\Services\I18n\TranslatorService;
use App\Services\Plugins\AbstractPlugin;
use App\Services\Plugins\PluginManager;
use App\Services\Plugins\PluginText;
use App\Services\Themes\MyBlogTwigExtension;

require_once __DIR__ . '/Support/TwigExtensionFactory.php';
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Плагин «Публикация с фронта» самодостаточен: манифест, маршруты, шаблон и статика.
 */
final class FrontendPostsPluginTest extends TestCase
{
    protected function tearDown(): void
    {
        PluginManager::forgetDiscovered();
    }

    public function testManifestAndLayout(): void
    {
        $root = dirname(__DIR__) . '/plugins/frontend-posts';
        $this->assertDirectoryExists($root);

        $manager = new PluginManager(new HookManager(), SettingsFactory::make(), dirname(__DIR__) . '/plugins');
        $manifest = $manager->manifest('frontend-posts');

        $this->assertNotNull($manifest, 'Плагин должен находиться в plugins/frontend-posts');
        $this->assertTrue($manifest['compatible'], implode('; ', $manager->errors()));
        $this->assertSame('plugin.frontend-posts.name', $manifest['name']);
        $this->assertSame('1.0.0', $manifest['version']);
        $this->assertSame('assets', $manifest['assets']);

        $this->assertCount(1, $manifest['routes']);
        $this->assertSame('/publish', $manifest['routes'][0]['prefix']);
        $this->assertFalse($manifest['routes'][0]['admin']);
        $this->assertFileExists($manifest['routes'][0]['file']);

        $this->assertSame([], $manifest['admin_menu']);
        $this->assertArrayHasKey('heading', $manifest['settings']['fields']);
        $this->assertArrayHasKey('intro', $manifest['settings']['fields']);

        $this->assertFileExists($root . '/plugin.php');
        $this->assertFileExists($root . '/routes.php');
        $this->assertFileExists($root . '/PublishController.php');
        $this->assertFileExists($root . '/assets/publish.css');
        $this->assertFileExists($root . '/assets/publish.js');
        $this->assertFileExists($root . '/templates/publish.twig');
        $this->assertFileExists(dirname(__DIR__) . '/themes/default/layout-bare.twig');
        $this->assertStringNotContainsString("\xEF\xBB\xBF", (string) file_get_contents($root . '/plugin.php'));
    }

    public function testPluginClassExtendsAbstractPlugin(): void
    {
        require_once dirname(__DIR__) . '/plugins/frontend-posts/plugin.php';

        $this->assertTrue(class_exists('Plugins\\FrontendPosts\\Plugin'));
        $this->assertTrue(is_subclass_of('Plugins\\FrontendPosts\\Plugin', AbstractPlugin::class));
    }

    public function testPublishTemplateCompiles(): void
    {
        $root = dirname(__DIR__);
        $loader = new FilesystemLoader([$root . '/themes/default']);
        $loader->addPath($root . '/plugins/frontend-posts/templates', 'plugin-frontend-posts');
        $twig = new Environment($loader, ['cache' => false, 'strict_variables' => true, 'autoescape' => 'html']);
        $twig->addExtension(TwigExtensionFactory::make());

        $template = $twig->load('@plugin-frontend-posts/publish.twig');

        $this->assertNotSame('', $template->getSourceContext()->getPath());
    }

    public function testMovedPagesAreNotOwnedByFrontendPosts(): void
    {
        $root = dirname(__DIR__) . '/plugins/frontend-posts';
        $routes = (string) file_get_contents($root . '/routes.php');
        $controller = (string) file_get_contents($root . '/PublishController.php');

        $this->assertStringNotContainsString("'/posts'", $routes);
        $this->assertStringNotContainsString("'/stats'", $routes);
        $this->assertStringNotContainsString('plugin.frontend-posts.posts', $routes);
        $this->assertStringNotContainsString('plugin.frontend-posts.stats', $routes);
        $this->assertStringNotContainsString('public function stats(): string', $controller);
        $this->assertFileDoesNotExist($root . '/templates/my-posts.twig');
        $this->assertFileDoesNotExist($root . '/templates/stats.twig');
        $this->assertStringNotContainsString('FILTER_USER_MENU_ITEMS', (string) file_get_contents($root . '/plugin.php'));
    }

    public function testPublishFormHasTagAutocomplete(): void
    {
        $root = dirname(__DIR__) . '/plugins/frontend-posts';

        $template = (string) file_get_contents($root . '/templates/publish.twig');
        $this->assertStringContainsString('data-tags-autocomplete', $template);
        $this->assertStringContainsString('plugin.frontend-posts.tags-suggest', $template);
        $this->assertStringContainsString("asset('js/admin-tags.js')", $template);

        $routes = (string) file_get_contents($root . '/routes.php');
        $this->assertStringContainsString("'/tags-suggest'", $routes);
        $this->assertStringContainsString('plugin.frontend-posts.tags-suggest', $routes);

        $controller = (string) file_get_contents($root . '/PublishController.php');
        $this->assertStringContainsString('public function tagsSuggest(): string', $controller);
        $this->assertStringContainsString('->taxonomy()->suggestTags', $controller);
        $this->assertStringContainsString('BinaryResponse::send', $controller);

        $css = (string) file_get_contents($root . '/assets/publish.css');
        $this->assertStringContainsString('.fp-tags-field .tags-suggest', $css);
        $this->assertStringContainsString('.fp-tags-field .tags-suggest-item', $css);
    }

    public function testPublishFormHasCoauthorPicker(): void
    {
        $root = dirname(__DIR__) . '/plugins/frontend-posts';

        $template = (string) file_get_contents($root . '/templates/publish.twig');
        $this->assertStringContainsString('data-coauthors', $template);
        $this->assertStringContainsString('name="co_authors[]"', $template);
        $this->assertStringContainsString('plugin.frontend-posts.coauthors-suggest', $template);
        $this->assertStringContainsString("asset('js/coauthors.js')", $template);

        $routes = (string) file_get_contents($root . '/routes.php');
        $this->assertStringContainsString("'/coauthors-suggest'", $routes);
        $this->assertStringContainsString('plugin.frontend-posts.coauthors-suggest', $routes);

        $controller = (string) file_get_contents($root . '/PublishController.php');
        $this->assertStringContainsString('public function coauthorsSuggest(): string', $controller);
        $this->assertStringContainsString('->userQuery()->suggestCoauthors', $controller);
        $this->assertStringContainsString('->entryAuthor()->forPost', $controller);

        $creator = (string) file_get_contents(dirname(__DIR__) . '/app/Services/Content/EntryCreator.php');
        $updater = (string) file_get_contents(dirname(__DIR__) . '/app/Services/Content/EntryUpdater.php');
        $persistence = (string) file_get_contents(dirname(__DIR__) . '/app/Services/Content/EntryPersistence.php');
        $this->assertStringContainsString('$this->persistence->create(', $creator);
        $this->assertStringContainsString('$this->persistence->update(', $updater);
        $this->assertStringContainsString('$this->entryAuthor->sync', $persistence);
        $this->assertStringContainsString('EntryPersistence $persistence', $updater);

        $css = (string) file_get_contents($root . '/assets/publish.css');
        $this->assertStringContainsString('.fp-coauthors-select', $css);
        $this->assertStringContainsString('.fp-coauthors-not-found', $css);
        $this->assertStringContainsString('.fp-price-field', $css);
        $this->assertStringContainsString('.fp-check', $css);
    }

    public function testPublishEditorUsesWideLayoutAndLeftToolbar(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__) . '/plugins/frontend-posts/assets/publish.css');
        $base = (string) file_get_contents(dirname(__DIR__) . '/public/assets/css/public-base.css');

        $this->assertStringContainsString('.page-shell--wide', $base);
        $this->assertStringNotContainsString(':has(', $css);
        $this->assertStringContainsString('.fp-editor .ce-block__content', $css);
        $this->assertStringContainsString('.fp-editor .ce-toolbar__content', $css);
        $this->assertStringContainsString('padding: 8px 12px 28px 4.25rem;', $css);
    }

    public function testPluginLangFilesHaveSameKeys(): void
    {
        $base = dirname(__DIR__) . '/plugins/frontend-posts/lang';

        foreach (['ru', 'en'] as $locale) {
            $path = $base . '/' . $locale . '.php';
            $this->assertFileExists($path, "Нет файла переводов {locale}.php");
            $data = require $path;
            $this->assertIsArray($data);

            foreach ($data as $key => $value) {
                $this->assertIsString($key);
                $this->assertIsString($value, "$locale.$key");
                $this->assertNotSame('', trim($value), "$locale.$key пустой");
            }
        }

        $ru = array_keys(require $base . '/ru.php');
        $en = array_keys(require $base . '/en.php');
        sort($ru);
        sort($en);

        $this->assertSame($ru, $en, 'Наборы переводов плагина различаются по ключам');
    }

    public function testManifestLabelsUsePluginTranslations(): void
    {
        $translator = TranslatorService::instance();
        $translator->setLocale('en');
        try {
            $this->assertSame(
                'Publish from the front end',
                PluginText::translate('frontend-posts', 'plugin.frontend-posts.menu_label')
            );
            $this->assertSame(
                'Page heading',
                PluginText::translate('frontend-posts', 'plugin.frontend-posts.settings_heading_label')
            );
            $this->assertSame(
                'Обычный текст',
                PluginText::translate('frontend-posts', 'Обычный текст')
            );
        } finally {
            $translator->setLocale('ru');
        }
    }
}
