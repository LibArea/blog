<?php

declare(strict_types=1);

use App\Http\Request;
use App\Models\Db;
use App\Models\Entry;
use App\Models\EntryAdminQuery;
use App\Models\EntryAutosave;
use App\Models\MenuItem;
use App\Models\Taxonomy;
use App\Services\Admin\EntryFormService;
use App\Services\I18n\ContentI18n;
use App\Services\I18n\ContentLocale;
use App\Services\Security\Csrf;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';
require_once __DIR__ . '/Support/SessionMock.php';
require_once __DIR__ . '/Support/RedirectMock.php';

final class EntryFormServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Db::setAdapter(null);
        unset($_COOKIE[Csrf::cookieName()]);
        ContentI18n::clear();
        ContentLocale::clear();
    }

    private function service(array $post): EntryFormService
    {
        $db = Db::adapter();

        return new EntryFormService(
            new Request($post),
            new SessionMock(),
            new RedirectMock(),
            new Taxonomy($db),
            new Entry($db),
            new EntryAdminQuery($db),
            new EntryAutosave($db),
            new MenuItem($db),
            new \App\Services\Content\EntryTaxonomies(new Taxonomy($db)),
            new \App\Services\Content\EditorJsSanitizer(new \App\Services\Hooks\HookManager()),
            static fn (string $key): string => $key
        );
    }

    private function csrfToken(): string
    {
        return Csrf::token();
    }

    public function testEmptyContentGivesNull(): void
    {
        $this->assertNull($this->service(['content_json' => '   '])->contentJson());
    }

    public function testBrokenJsonGivesNull(): void
    {
        $this->assertNull($this->service(['content_json' => '{"blocks":'])->contentJson());
    }

    public function testJsonWithoutBlocksGivesNull(): void
    {
        $this->assertNull($this->service(['content_json' => '{"time":1}'])->contentJson());
    }

    public function testValidContentIsSanitized(): void
    {
        $json = (string) json_encode([
            'time' => 1,
            'version' => '2.31.7',
            'blocks' => [
                ['type' => 'paragraph', 'data' => ['text' => 'Текст']],
                ['type' => 'unknown-block', 'data' => ['text' => 'Мусор']],
            ],
        ], JSON_UNESCAPED_UNICODE);

        $result = $this->service(['content_json' => $json])->contentJson();

        $this->assertIsString($result);
        $decoded = json_decode((string) $result, true);
        $this->assertIsArray($decoded);
        $this->assertCount(1, $decoded['blocks']);
        $this->assertSame('paragraph', $decoded['blocks'][0]['type']);
        $this->assertStringNotContainsString('unknown-block', (string) $result);
    }

    public function testContentWithScriptUrlIsRejected(): void
    {
        $json = (string) json_encode([
            'blocks' => [
                ['type' => 'image', 'data' => ['file' => ['url' => 'javascript:alert(1)']]],
            ],
        ]);

        $result = $this->service(['content_json' => $json])->contentJson();

        $this->assertNull($result);
    }

    public function testDraftHasNoPublicationDate(): void
    {
        $service = $this->service(['published_at' => '2030-01-01 10:00']);

        $this->assertNull($service->publishedAt('draft'));
    }

    public function testPublishedWithoutDateLeavesDateToDatabase(): void
    {
        $service = $this->service(['published_at' => '']);

        $this->assertNull($service->publishedAt('published'));
    }

    public function testFutureDateIsKept(): void
    {
        $service = $this->service(['published_at' => '2030-01-02 10:30']);

        $this->assertSame('2030-01-02 10:30:00', $service->publishedAt('published'));
    }

    public function testInvalidDateLeavesDateToDatabase(): void
    {
        $service = $this->service(['published_at' => 'не дата']);

        $this->assertNull($service->publishedAt('published'));
    }

    public function testTypedDataCollectsCommonTypeFields(): void
    {
        Db::setAdapter(new MockDatabase());
        $token = $this->csrfToken();

        $data = $this->service([
            'csrf' => $token,
            'title' => '  Отзыв о книге  ',
            'slug' => '',
            'status' => 'published',
            'published_at' => '2030-01-02 10:30',
            'excerpt' => '  Коротко  ',
            'category_id' => '7',
            'cover_id' => '12',
            'tags' => ' книги, отзывы ,, ',
            'seo_title' => '  Заголовок для поиска  ',
            'seo_description' => str_repeat('я', 300),
            'in_sitemap' => '1',
        ])->validateTypedData('review');

        $this->assertSame('review', $data['type']);
        $this->assertSame('published', $data['status']);
        $this->assertSame('Отзыв о книге', $data['title']);
        $this->assertSame('otzyv-o-knige', $data['slug']);
        $this->assertSame('Коротко', $data['excerpt']);
        $this->assertSame('2030-01-02 10:30:00', $data['published_at']);
        $this->assertSame(7, $data['category_id']);
        $this->assertSame(12, $data['cover_id']);
        $this->assertSame(['книги', 'отзывы'], $data['tags']);
        $this->assertSame('Заголовок для поиска', $data['seo_title']);
        $this->assertSame(255, mb_strlen((string) $data['seo_description']));
        $this->assertSame(1, $data['in_sitemap']);
    }

    public function testTypedDataDefaultsForDraftWithoutExtraFields(): void
    {
        Db::setAdapter(new MockDatabase());
        $token = $this->csrfToken();

        $data = $this->service([
            'csrf' => $token,
            'title' => 'Заметка',
            'status' => 'unknown',
            'published_at' => '2030-01-02 10:30',
        ])->validateTypedData('note');

        $this->assertSame('draft', $data['status']);
        $this->assertNull($data['published_at']);
        $this->assertNull($data['category_id']);
        $this->assertNull($data['cover_id']);
        $this->assertSame([], $data['tags']);
        $this->assertNull($data['seo_title']);
        $this->assertNull($data['seo_description']);
        $this->assertSame(0, $data['in_sitemap']);
    }

    public function testTypedDataAcceptsPendingStatus(): void
    {
        Db::setAdapter(new MockDatabase());
        $token = $this->csrfToken();

        $data = $this->service([
            'csrf' => $token,
            'title' => 'Очередь модерации',
            'status' => 'pending',
        ])->validateTypedData('review');

        $this->assertSame('pending', $data['status']);
        $this->assertNull($data['published_at']);
    }

    public function testContentStateDistinguishesAbsentFailureAndClear(): void
    {
        $absent = $this->service(['title' => 'Без поля']);
        $this->assertNull($absent->contentJson());
        $this->assertSame('absent', $absent->contentState());
        $this->assertNull($absent->contentError());

        $blank = $this->service(['content_json' => '   ']);
        $this->assertNull($blank->contentJson());
        $this->assertSame('empty', $blank->contentState());
        $this->assertSame('empty', $blank->contentError());

        $clear = $this->service(['content_json' => '{"time":1,"blocks":[]}']);
        $this->assertNull($clear->contentJson());
        $this->assertSame('clear', $clear->contentState());
        $this->assertNull($clear->contentError());

        $valid = $this->service(['content_json' => '{"time":1,"blocks":[{"type":"paragraph","data":{"text":"Текст"}}]}']);
        $this->assertNotNull($valid->contentJson());
        $this->assertSame('present', $valid->contentState());
    }

    public function testPublishedAtKeepsFutureDateForPendingQueue(): void
    {
        $service = $this->service(['published_at' => '2030-01-02T10:30']);

        $this->assertSame('2030-01-02 10:30:00', $service->publishedAt('pending'));
        $this->assertSame('2030-01-02 10:30:00', $service->publishedAt('published'));
        $this->assertNull($service->publishedAt('draft'));
    }

    public function testAutosaveRejectsEmptyContent(): void
    {
        $result = $this->service(['title' => 'Черновик'])->autosave(1, 1);

        $this->assertSame(0, $result['ok']);
        $this->assertSame('admin.autosave_empty', $result['message'] ?? null);
    }

    public function testAutosaveRejectsBrokenContent(): void
    {
        $result = $this->service(['content_json' => '{"blocks":'])->autosave(1, 1);

        $this->assertSame(0, $result['ok']);
        $this->assertSame('admin.content_invalid', $result['message'] ?? null);
    }

    public function testPageDataAcceptsAllowedLocale(): void
    {
        Db::setAdapter(new MockDatabase());
        ContentI18n::useConfig([
            'default_locale' => 'ru',
            'locales' => ['ru', 'en'],
            'url' => ['strategy' => 'prefix'],
        ]);
        $token = $this->csrfToken();

        $data = $this->service([
            'csrf' => $token,
            'title' => 'About',
            'slug' => 'about-en',
            'status' => 'draft',
            'locale' => 'en',
        ])->validatePageData();

        $this->assertSame('en', $data['locale']);
        $this->assertSame('about-en', $data['slug']);
    }

    public function testPageUpdatePreservesExistingLocale(): void
    {
        $db = (new MockDatabase())->rowsForPrefix('SELECT p.`id`', [
            ['id' => 10, 'locale' => 'ru', 'translation_group' => 'group-1', 'type' => 'page'],
        ]);
        Db::setAdapter($db);
        ContentI18n::useConfig([
            'default_locale' => 'ru',
            'locales' => ['ru', 'en'],
            'url' => ['strategy' => 'prefix'],
        ]);
        $token = $this->csrfToken();

        $data = $this->service([
            'csrf' => $token,
            'title' => 'О компании',
            'slug' => 'about',
            'status' => 'draft',
            'locale' => 'en',
        ])->validatePageData(10);

        $this->assertSame('ru', $data['locale']);
    }

    public function testPageDataUsesDefaultLocaleForUnknownLocale(): void
    {
        Db::setAdapter(new MockDatabase());
        ContentI18n::useConfig([
            'default_locale' => 'ru',
            'locales' => ['ru', 'en'],
            'url' => ['strategy' => 'prefix'],
        ]);
        $token = $this->csrfToken();

        $data = $this->service([
            'csrf' => $token,
            'title' => 'О компании',
            'slug' => 'about',
            'status' => 'draft',
            'locale' => 'de',
        ])->validatePageData();

        $this->assertSame('ru', $data['locale']);
    }
}
