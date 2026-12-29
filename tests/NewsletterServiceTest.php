<?php

declare(strict_types=1);

use App\Models\Db;
use App\Repositories\SettingsLocator;
use App\Services\I18n\ContentI18n;
use App\Services\I18n\ContentLocale;
use App\Services\I18n\Locales;
use Plugins\Newsletter\NewsletterService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';
require_once dirname(__DIR__) . '/plugins/newsletter/NewsletterService.php';

/** Проверки ядра рассылки: отписка снимает ожидающие задания очереди. */
final class NewsletterServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Db::setAdapter(null);
        SettingsLocator::reset();
        ContentI18n::clear();
        ContentLocale::clear();
        Locales::clear();
    }

    public function testIsPublishableRejectsQuestionType(): void
    {
        $service = new NewsletterService();

        $post = [
            'type' => 'post',
            'status' => 'published',
            'visibility' => 'public',
            'password_hash' => null,
            'price' => 0,
            'published_at' => '2026-01-01 00:00:00',
        ];
        $this->assertTrue($service->isPublishable($post));

        $question = $post + [];
        $question['type'] = 'question';
        $this->assertFalse($service->isPublishable($question));
    }

    public function testEntryUrlUsesTypeRouteAndExplicitLocale(): void
    {
        ContentI18n::useConfig([
            'default_locale' => 'ru',
            'url' => [
                'strategy' => 'prefix',
                'default_locale_prefix' => false,
                'ignore_prefixes' => ['/admin'],
            ],
        ]);
        ContentLocale::set('ru');

        $service = new NewsletterService();
        $this->assertStringEndsWith('/en/hello', $service->entryUrl([
            'type' => 'post',
            'slug' => 'hello',
            'locale' => 'en',
        ]));
        $this->assertStringEndsWith('/hello', $service->entryUrl([
            'type' => 'post',
            'slug' => 'hello',
            'locale' => 'ru',
        ]));
        // Неизвестный тип — пустая ссылка, а не путь обычной статьи.
        $this->assertSame('', $service->entryUrl([
            'type' => 'missing_type',
            'slug' => 'hello',
            'locale' => 'en',
        ]));
    }

    public function testPostUrlUsesCampaignEntryTypeAndLocale(): void
    {
        ContentI18n::useConfig([
            'default_locale' => 'ru',
            'url' => [
                'strategy' => 'prefix',
                'default_locale_prefix' => false,
                'ignore_prefixes' => ['/admin'],
            ],
        ]);

        $service = new NewsletterService();
        $this->assertStringEndsWith('/en/hello', $service->postUrl([
            'post_type' => 'post',
            'post_slug' => 'hello',
            'post_locale' => 'en',
        ]));
    }

    public function testPublishablePostsQueryLimitedToEntriesOfPostType(): void
    {
        SettingsLocator::reset();
        $mock = new MockDatabase();
        $mock->rowsForPrefix('SELECT `setting_key`', []);
        $mock->rowsForNext([
            ['id' => 1, 'type' => 'post', 'title' => 'Статья', 'slug' => 'article', 'locale' => 'ru'],
        ]);
        Db::setAdapter($mock);

        $rows = (new NewsletterService())->publishablePosts(10);

        $this->assertCount(1, $rows);
        $this->assertSame('article', $rows[0]['slug']);

        $entryQuery = null;
        foreach ($mock->queries() as $query) {
            if (str_starts_with($query[0], 'SELECT id, type, title, slug, locale FROM entries')) {
                $entryQuery = $query;
            }
        }
        $this->assertNotNull($entryQuery);
        $this->assertStringContainsString('type = ?', $entryQuery[0]);
        $this->assertSame('post', $entryQuery[1][0]);
    }

    public function testUnsubscribeCancelsPendingQueueForSubscriber(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            ['id' => 5, 'email' => 'reader@example.com', 'status' => 'confirmed', 'token' => 'tok'],
        ]);
        Db::setAdapter($mock);

        $email = (new NewsletterService())->unsubscribe('tok');

        $this->assertSame('reader@example.com', $email);
        $sql = implode("\n", array_map(static fn (array $q): string => $q[0], $mock->queries()));
        $this->assertStringContainsString('UPDATE newsletter_subscribers', $sql);
        $this->assertStringContainsString('UPDATE newsletter_queue', $sql);
        $this->assertStringContainsString("error = 'unsubscribed'", $sql);
    }
}
