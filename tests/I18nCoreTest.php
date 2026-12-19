<?php

declare(strict_types=1);

use App\Models\Db;
use App\Services\I18n\CatalogLoader;
use App\Services\I18n\LocaleResolver;
use App\Services\I18n\Locales;
use App\Services\I18n\TranslatorService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

/**
 * Ядро i18n: реестр локалей, выбор языка и совместимость TranslatorService.
 */
final class I18nCoreTest extends TestCase
{
    protected function tearDown(): void
    {
        Db::setAdapter(null);
        TranslatorService::instance()->setLocale('ru');
        Locales::clear();
    }

    public function testLocalesRegistryAndFallbackChain(): void
    {
        $this->assertSame(['ru', 'en'], Locales::supported());
        $this->assertSame('ru', Locales::default());
        $this->assertSame('en', Locales::canonical('en_US'));
        $this->assertSame('en', Locales::canonical('en-US'));
        $this->assertSame('ru', Locales::canonical('ru-RU'));
        $this->assertNull(Locales::canonical('de-DE'));
        $this->assertSame('en-US', Locales::normalizeTag('en_us'));
        $this->assertSame('', Locales::normalizeTag('bad tag!'));
        $this->assertSame(['en', 'ru'], Locales::get('en')->fallbackChain());
        $this->assertSame(['ru', 'en'], Locales::get('ru')->fallbackChain());
        $this->assertSame(['ru' => 'Русский', 'en' => 'English'], Locales::options());
    }

    public function testAcceptLanguageUsesQualityAndIgnoresUnsupported(): void
    {
        $this->assertSame('ru', LocaleResolver::fromAcceptLanguage('fr-FR, en-US;q=0.8, ru;q=0.9'));
        $this->assertSame('en', LocaleResolver::fromAcceptLanguage('en-US,ru;q=0.5'));
        $this->assertSame('en', LocaleResolver::fromAcceptLanguage('de-DE, *;q=0.9, en;q=0.1'));
        $this->assertNull(LocaleResolver::fromAcceptLanguage('de-DE, fr;q=0.5'));
        $this->assertNull(LocaleResolver::fromAcceptLanguage('en;q=0'));
    }

    public function testResolveOrderCookieAndExplicitOverride(): void
    {
        $server = ['HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.9'];

        $this->assertSame('en', LocaleResolver::resolve(0, $server, []));
        $this->assertSame('ru', LocaleResolver::resolve(0, $server, ['lang' => 'ru']));
        $this->assertSame('en', LocaleResolver::resolve(0, $server, ['lang' => 'de']));
        $this->assertSame('ru', LocaleResolver::resolve(0, $server, ['lang' => 'de'], 'ru'));
        $this->assertSame('en', LocaleResolver::resolve(0, $server, ['lang' => 'ru'], 'en'));
    }

    public function testUserPreferenceOverridesCookieAndAcceptLanguage(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([['meta_value' => 'en']]);
        Db::setAdapter($mock);

        $this->assertSame('en', LocaleResolver::resolve(5, ['HTTP_ACCEPT_LANGUAGE' => 'ru'], ['lang' => 'ru']));
        $queries = $mock->queries();
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('user_meta', $queries[0][0]);
        $this->assertSame([5, 'locale'], $queries[0][1]);
    }

    public function testSaveUserPreferenceWritesUserMeta(): void
    {
        $mock = new MockDatabase();
        Db::setAdapter($mock);

        $this->assertTrue(LocaleResolver::saveUserPreference(5, 'en_US'));
        $this->assertFalse(LocaleResolver::saveUserPreference(5, 'de'));
        $this->assertFalse(LocaleResolver::saveUserPreference(0, 'en'));

        $queries = $mock->queries();
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('INSERT INTO `user_meta`', $queries[0][0]);
        $this->assertSame([5, 'locale', 'en'], $queries[0][1]);
    }

    public function testTranslatorServiceKeepsPublicApiAndPluralRules(): void
    {
        $translator = TranslatorService::instance();
        $ru = CatalogLoader::loadCore('ru');
        $en = CatalogLoader::loadCore('en');

        $translator->setLocale('en');
        $this->assertSame('en', $translator->locale());
        $this->assertSame($en['nav.home'], $translator->t('nav.home'));
        $this->assertSame('1 post', $translator->n('post.count', 1));
        $this->assertSame('2 posts', $translator->n('post.count', 2));

        $translator->setLocale('ru');
        $this->assertSame($ru['nav.home'], $translator->t('nav.home'));
        $this->assertSame('1 пост', $translator->n('post.count', 1));
        $this->assertSame('2 поста', $translator->n('post.count', 2));
        $this->assertSame('5 постов', $translator->n('post.count', 5));

        $translator->setLocale('unknown');
        $this->assertSame('ru', $translator->locale());
    }

    public function testCatalogLoaderReadsCoreAndPluginCatalogs(): void
    {
        $ru = CatalogLoader::loadCore('ru');
        $this->assertArrayHasKey('nav.home', $ru);

        $pluginEn = CatalogLoader::loadPlugin('frontend-posts', 'en');
        $this->assertArrayHasKey('plugin.frontend-posts.menu_label', $pluginEn);
        $this->assertSame([], CatalogLoader::loadPlugin('../bad', 'en'));
    }
}
