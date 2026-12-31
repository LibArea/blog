<?php

declare(strict_types=1);

use App\Models\Entry;
use App\Services\Admin\EntryAdminService;
use App\Services\Admin\EntryFormService;
use App\Services\I18n\ContentI18n;
use App\Services\I18n\ContentLocale;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';
require_once __DIR__ . '/Support/SessionMock.php';
require_once __DIR__ . '/Support/RedirectMock.php';

final class EntryTranslationTest extends TestCase
{
    protected function tearDown(): void
    {
        \App\Models\Db::setAdapter(null);
        ContentI18n::clear();
        ContentLocale::clear();
    }

    public function testCreatePostStoresLocaleAndTranslationGroup(): void
    {
        $db = new MockDatabase();
        \App\Models\Db::setAdapter($db);

        $id = (new Entry(\App\Models\Db::adapter()))->createPost([
            'type' => 'post',
            'locale' => 'en',
            'translation_group' => 'group-1',
            'status' => 'draft',
            'title' => 'Hello',
            'slug' => 'hello-en',
            'author_id' => 1,
        ]);

        $this->assertSame(1, $id);
        $queries = $db->queries();
        $this->assertNotEmpty($queries);
        $this->assertStringContainsString('`locale`', $queries[0][0]);
        $this->assertStringContainsString('`translation_group`', $queries[0][0]);
        $this->assertContains('en', $queries[0][1]);
        $this->assertContains('group-1', $queries[0][1]);
    }

    public function testCreatePostGeneratesGroupWhenMissing(): void
    {
        $db = new MockDatabase();
        \App\Models\Db::setAdapter($db);

        (new Entry(\App\Models\Db::adapter()))->createPost([
            'type' => 'post',
            'locale' => 'ru',
            'status' => 'draft',
            'title' => 'Привет',
            'slug' => 'privet',
            'author_id' => 1,
        ]);

        $params = $db->queries()[0][1] ?? [];
        $this->assertContains('ru', $params);
        $group = $params[2] ?? '';
        $this->assertIsString($group);
        $this->assertSame(32, strlen($group));
    }

    public function testUniqueSlugChecksRequestedLocale(): void
    {
        $db = (new MockDatabase())
            ->rowsForNext([['id' => 1]])
            ->rowsForNext([]);
        \App\Models\Db::setAdapter($db);

        $slug = (new Entry(\App\Models\Db::adapter()))->uniqueSlug('hello', null, 'en');

        $this->assertSame('hello-2', $slug);
        $queries = $db->queries();
        $this->assertStringContainsString('`locale` = ?', $queries[0][0]);
        $this->assertContains('en', $queries[0][1]);
    }

    public function testSlugCheckUsesHistoryOfSameLocale(): void
    {
        $db = new MockDatabase();
        \App\Models\Db::setAdapter($db);

        $this->assertFalse((new Entry(\App\Models\Db::adapter()))->slugExists('hello', null, 'en'));
        $queries = $db->queries();
        $this->assertCount(2, $queries);
        $this->assertStringContainsString('`locale` = ?', $queries[0][0]);
        $this->assertContains('en', $queries[0][1]);
        $this->assertStringContainsString('`locale` = ?', $queries[1][0]);
        $this->assertContains('en', $queries[1][1]);
    }

    public function testLocaleConditionHidesDisabledLanguageTranslations(): void
    {
        ContentI18n::useConfig([
            'enabled' => true,
            'default_locale' => 'ru',
            'locales' => ['ru'],
        ]);
        ContentLocale::set(null);

        [$sql, $params] = \App\Models\EntryQuery::localeCondition();

        $this->assertSame(' AND p.`locale` = ?', $sql);
        $this->assertSame(['ru'], $params);
    }

    public function testLocaleFallbackSubqueryRequiresPublishedDate(): void
    {
        ContentI18n::useConfig([
            'enabled' => true,
            'default_locale' => 'ru',
            'locales' => ['ru', 'en'],
            'fallback' => true,
        ]);
        ContentLocale::set('en');

        [$sql, $params] = \App\Models\EntryQuery::localeCondition();

        $this->assertStringContainsString("tr.`status` = 'published'", $sql);
        $this->assertStringContainsString('tr.`deleted_at` IS NULL', $sql);
        $this->assertStringContainsString('tr.`published_at` IS NOT NULL', $sql);
        $this->assertStringContainsString('tr.`published_at` <= NOW()', $sql);
        $this->assertSame(['en', 'ru', 'en'], $params);
    }

    public function testCreateTranslationRejectsUnsupportedLocale(): void
    {
        ContentI18n::useConfig([
            'default_locale' => 'ru',
            'locales' => ['ru', 'en'],
        ]);

        $db = new MockDatabase();
        $forms = new EntryFormService(
            new \App\Http\Request([]),
            new SessionMock(),
            new RedirectMock(),
            new \App\Models\Taxonomy($db),
            new Entry($db),
            new \App\Models\EntryAdminQuery($db),
            new \App\Models\EntryAutosave($db),
            new \App\Models\MenuItem($db),
            new \App\Services\Content\EntryTaxonomies(new \App\Models\Taxonomy($db)),
            new \App\Services\Content\EditorJsSanitizer(new \App\Services\Hooks\HookManager()),
            static fn (string $key): string => $key
        );
        $persistence = new \App\Services\Content\EntryPersistence(
            $db,
            new Entry($db),
            new \App\Models\EntryAdminQuery($db),
            new \App\Models\EntryAuthor($db),
            new \App\Models\EntryRevision($db),
            new \App\Models\EntrySlug($db),
            new \App\Services\Content\EntryTaxonomies(new \App\Models\Taxonomy($db)),
        );
        $service = new EntryAdminService(
            $forms,
            $persistence,
            $db,
            new \App\Models\EntryAdminQuery($db),
            new Entry($db),
            new \App\Models\Taxonomy($db),
            new \App\Models\EntryAuthor($db),
            new \App\Models\EntryAutosave($db),
            new \App\Models\EntryRevision($db),
        );

        $this->expectException(\InvalidArgumentException::class);
        $service->createTranslation(1, 'de', 1);
    }
}
