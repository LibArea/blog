<?php

declare(strict_types=1);

use App\Services\Content\EntryTypes;
use PHPUnit\Framework\TestCase;

/**
 * Реестр типов: ядро спрашивает «что это за тип», а не перебирает 'post'/'page'.
 */
final class EntryTypesTest extends TestCase
{
    protected function tearDown(): void
    {
        EntryTypes::forget();
    }

    public function testKnownTypesAreLoaded(): void
    {
        $this->assertSame(['post', 'page', 'question'], array_keys(EntryTypes::all()));
        $this->assertTrue(EntryTypes::exists('question'));
        $this->assertFalse(EntryTypes::exists('product'));
    }

    public function testAddressFollowsTypeRoute(): void
    {
        $this->assertSame('/privet', EntryTypes::url('post', 'privet'));
        $this->assertSame('/o-bloge', EntryTypes::url('page', 'o-bloge'));
        $this->assertSame('/questions/kak-nastroit', EntryTypes::url('question', 'kak-nastroit'));
    }

    public function testFeedAndSearchFlags(): void
    {
        $this->assertTrue(EntryTypes::inFeed('post'));
        $this->assertTrue(EntryTypes::inFeed('question'));
        // В ленту попадают только публичные типы: вопрос по умолчанию скрыт.
        $this->assertNotContains('question', EntryTypes::feedTypes());

        $this->assertTrue(EntryTypes::inSearch('post'));
        $this->assertTrue(EntryTypes::inSearch('question'));

        EntryTypes::useTypes([
            'news' => EntryTypes::normalizeType('news', ['public' => true, 'feed' => true]),
        ]);
        $this->assertSame(['news'], EntryTypes::feedTypes());
    }

    public function testSitemapFlags(): void
    {
        $this->assertTrue(EntryTypes::inSitemap('post'));
        $this->assertTrue(EntryTypes::inSitemap('page'));
        $this->assertTrue(EntryTypes::inSitemap('question'));
    }

    public function testCommentsForPostsAndQuestions(): void
    {
        $this->assertTrue(EntryTypes::hasComments('post'));
        $this->assertFalse(EntryTypes::hasComments('page'));
        $this->assertTrue(EntryTypes::hasComments('question'));
        $this->assertSame(['post', 'question'], EntryTypes::commentableTypes());
    }

    public function testCapabilityPerType(): void
    {
        $this->assertSame('content.edit', EntryTypes::capability('post'));
        $this->assertSame('page.manage', EntryTypes::capability('page'));
        $this->assertSame('content.edit', EntryTypes::capability('question'));
        $this->assertSame('content.edit', EntryTypes::capability('unknown'));
    }

    public function testAuthorCreateIsDeniedForPagesAndQuestions(): void
    {
        $this->assertTrue(EntryTypes::allowsAuthorCreate('post'));
        $this->assertFalse(EntryTypes::allowsAuthorCreate('page'));
        $this->assertFalse(EntryTypes::allowsAuthorCreate('question'));
        $this->assertTrue((bool) EntryTypes::normalizeType('x', [])['author_create']);
        $this->assertFalse((bool) EntryTypes::normalizeType('x', ['author_create' => false])['author_create']);
    }

    public function testPriorityOrdersPostBeforePage(): void
    {
        // routable() читает настройку публичности из БД, поэтому порядок
        // проверяем по конфигу: post раньше page, page раньше question.
        $this->assertLessThan(EntryTypes::get('page')['priority'], EntryTypes::get('post')['priority']);
        $this->assertLessThan(EntryTypes::get('question')['priority'], EntryTypes::get('page')['priority']);
    }

    public function testQuestionIsPrivateByDefault(): void
    {
        $this->assertFalse((bool) EntryTypes::get('question')['public']);
        $this->assertNull(EntryTypes::get('question')['settings_flag']);
    }

    public function testModerationFlagIsOffByDefaultAndCanBeDeclared(): void
    {
        $this->assertFalse(EntryTypes::moderation('post'));

        EntryTypes::useTypes([
            'review' => EntryTypes::normalizeType('review', [
                'route' => '/reviews/{slug}',
                'template' => 'blog/page',
                'moderation' => true,
            ]),
        ]);

        $this->assertTrue(EntryTypes::moderation('review'));
        $this->assertTrue((bool) EntryTypes::normalizeType('x', ['moderation' => '1'])['moderation']);
    }
}
