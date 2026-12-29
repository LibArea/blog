<?php

declare(strict_types=1);

use App\Models\Db;
use App\Repositories\SettingsLocator;
use App\Services\Content\EntryTypes;
use App\Services\Http\Url;
use App\Services\I18n\ContentI18n;
use App\Services\I18n\ContentLocale;
use App\Services\I18n\DateFormatter;
use App\Services\I18n\Locales;
use App\Services\I18n\TranslatorService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

/**
 * Подготовка к переводу контента: конфиг, язык контента, построитель URL
 * и явная локаль в переводчике/форматтере.
 */
final class I18nContentPrepTest extends TestCase
{
    protected function setUp(): void
    {
        ContentI18n::useConfig(null);
        ContentLocale::clear();
        Locales::clear();
        TranslatorService::instance()->setLocale('ru');
    }

    protected function tearDown(): void
    {
        Db::setAdapter(null);
        SettingsLocator::reset();
        ContentI18n::clear();
        ContentLocale::clear();
        Locales::clear();
        TranslatorService::instance()->setLocale('ru');
    }

    public function testDefaultConfigPreparesContentModel(): void
    {
        $this->assertFalse(ContentI18n::enabled());
        $this->assertSame('none', ContentI18n::urlStrategy());
        $this->assertFalse(ContentI18n::defaultLocalePrefix());
        $this->assertSame('translation_group', ContentI18n::groupKey());
        $this->assertTrue(ContentI18n::fallbackEnabled());
        $this->assertContains('post', ContentI18n::translatableTypes());
        $this->assertContains('category', ContentI18n::translatableTaxonomies());
        $this->assertFalse(ContentI18n::hreflangEnabled());
        $this->assertSame('ru', ContentLocale::defaultLocale());
        $this->assertSame('ru', ContentLocale::current());
    }

    public function testContentLocaleIsIndependentFromInterfaceLocale(): void
    {
        TranslatorService::instance()->setLocale('en');

        $this->assertSame('ru', ContentLocale::current());

        ContentLocale::set('en');
        $this->assertSame('en', ContentLocale::current());

        ContentLocale::set(null);
        $this->assertSame('ru', ContentLocale::current());
    }

    public function testPrefixStrategyBuildsContentUrls(): void
    {
        ContentI18n::useConfig([
            'default_locale' => 'ru',
            'url' => [
                'strategy' => 'prefix',
                'default_locale_prefix' => false,
                'ignore_prefixes' => ['/admin'],
            ],
        ]);
        ContentLocale::set('en');

        $this->assertSame('en', ContentLocale::current());
        $this->assertSame('/en/search', Url::content('/search'));
        $this->assertSame('/en/hello', Url::post('hello'));
        $this->assertSame('/en/category/php', Url::term('category', 'php'));
        $this->assertSame('/en/author/evg', Url::author('evg'));
        $this->assertSame('/en', Url::content('/'));
        $this->assertSame('/search', Url::content('/search', 'ru'));
        $this->assertSame('/en/search?q=1#top', Url::content('/search?q=1#top'));
        $this->assertSame('/en/search', Url::content('/en/search'));
        $this->assertSame('/en/hello', EntryTypes::url('post', 'hello'));

        ContentLocale::set('ru');
        $this->assertSame('/search', Url::content('/search'));
        $this->assertSame('/hello', Url::post('hello'));
    }

    public function testPrefixForDefaultLocaleCanBeEnabled(): void
    {
        ContentI18n::useConfig([
            'default_locale' => 'ru',
            'url' => [
                'strategy' => 'prefix',
                'default_locale_prefix' => true,
                'ignore_prefixes' => ['/admin'],
            ],
        ]);

        $this->assertSame('/ru/search', Url::content('/search', 'ru'));
        $this->assertSame('/en/search', Url::content('/search', 'en'));
    }

    public function testAdminSettingsOverrideContentConfig(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForPrefix('SELECT `setting_key`', [
            ['setting_key' => 'site.default_lang', 'setting_value' => 'ru'],
            ['setting_key' => 'content_i18n.enabled', 'setting_value' => '1'],
            ['setting_key' => 'content_i18n.url_strategy', 'setting_value' => 'prefix'],
            ['setting_key' => 'content_i18n.default_locale_prefix', 'setting_value' => '0'],
            ['setting_key' => 'content_i18n.locales', 'setting_value' => '["ru","en"]'],
        ]);
        Db::setAdapter($mock);
        SettingsLocator::reset();
        ContentI18n::clear();
        ContentLocale::clear();

        $this->assertTrue(ContentI18n::enabled());
        $this->assertSame('prefix', ContentI18n::urlStrategy());
        $this->assertFalse(ContentI18n::defaultLocalePrefix());
        $this->assertSame(['ru', 'en'], ContentI18n::contentLocales());
        $this->assertSame(['en'], ContentLocale::prefixedLocales());
    }

    public function testPrefixedLocalesExcludeDefaultLocale(): void
    {
        $this->assertSame([], ContentLocale::prefixedLocales());
        $this->assertSame('search', ContentLocale::routeName('search'));

        ContentI18n::useConfig([
            'enabled' => true,
            'default_locale' => 'ru',
            'url' => [
                'strategy' => 'prefix',
                'default_locale_prefix' => false,
                'ignore_prefixes' => ['/admin'],
            ],
        ]);

        $this->assertSame(['en'], ContentLocale::prefixedLocales());
        $this->assertSame('en.search', ContentLocale::routeName('search', 'en'));
        $this->assertSame('search', ContentLocale::routeName('search', 'ru'));
        $this->assertSame('en.category.show', ContentLocale::routeName('category.show', 'en'));

        ContentLocale::set('en');
        $this->assertSame('en.search', ContentLocale::routeName('search'));
        ContentLocale::set('ru');
        $this->assertSame('search', ContentLocale::routeName('search'));
    }

    public function testContentRouteRespectsLocalePrefix(): void
    {
        $this->assertSame('/search', content_route('search'));

        ContentI18n::useConfig([
            'enabled' => true,
            'default_locale' => 'ru',
            'url' => [
                'strategy' => 'prefix',
                'default_locale_prefix' => false,
                'ignore_prefixes' => ['/admin'],
            ],
        ]);

        $this->assertSame('/search', content_route('search', [], 'get', 'ru'));
        $this->assertSame('/en/search', content_route('search', [], 'get', 'en'));
        $this->assertSame('/en', content_route('homepage', [], 'get', 'en'));
        $this->assertSame('/en/hello', content_route('post', ['slug' => 'hello'], 'get', 'en'));
        $this->assertSame('/en/contact', content_route('contact.submit', [], 'post', 'en'));

        ContentLocale::set('en');
        $this->assertSame('/en/search', content_route('search'));
    }

    public function testParsePathDetectsLocalePrefixOnlyWhenEnabled(): void
    {
        $this->assertSame(['locale' => null, 'path' => '/en/search'], ContentLocale::parsePath('/en/search'));

        ContentI18n::useConfig([
            'default_locale' => 'ru',
            'url' => [
                'strategy' => 'prefix',
                'default_locale_prefix' => false,
                'ignore_prefixes' => ['/admin'],
            ],
        ]);

        $this->assertSame(['locale' => 'en', 'path' => '/search?q=1'], ContentLocale::parsePath('/en/search?q=1'));
        $this->assertSame(['locale' => 'en', 'path' => '/'], ContentLocale::parsePath('/en'));
        $this->assertSame(['locale' => null, 'path' => '/admin/users'], ContentLocale::parsePath('/admin/users'));
        $this->assertSame(['locale' => null, 'path' => '/ru/search'], ContentLocale::parsePath('/ru/search'));
    }

    public function testExplicitLocaleInTranslatorAndFormatter(): void
    {
        $translator = TranslatorService::instance();
        $en = require dirname(__DIR__) . '/app/Lang/en/common.php';
        $ru = require dirname(__DIR__) . '/app/Lang/ru/common.php';

        $this->assertSame($en['nav.home'], $translator->t('nav.home', [], 'en'));
        $this->assertSame($ru['nav.home'], $translator->t('nav.home'));
        $this->assertSame('ru', $translator->locale());
        $this->assertSame('1 post', $translator->n('post.count', 1, [], 'en'));
        $this->assertSame('2 posts', $translator->n('post.count', 2, [], 'en'));
        $this->assertSame('1 пост', $translator->n('post.count', 1));
        $this->assertSame('Article series', $translator->pluginText('series', 'plugin.series.name', [], 'en'));
        $this->assertSame('Серия статей', $translator->pluginText('series', 'plugin.series.name'));

        $this->assertSame('December 9, 2026', DateFormatter::format('2026-12-09 14:05', 'long', 'en'));
        $this->assertSame('9 декабря 2026', DateFormatter::format('2026-12-09 14:05', 'long'));

        $translator->setLocale('en');
        $this->assertSame('December 9, 2026', DateFormatter::format('2026-12-09 14:05', 'long'));
        $this->assertSame('9 декабря 2026', DateFormatter::format('2026-12-09 14:05', 'long', 'ru'));
    }
}
