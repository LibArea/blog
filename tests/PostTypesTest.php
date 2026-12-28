<?php

declare(strict_types=1);

use App\Services\Content\PostTypes;
use PHPUnit\Framework\TestCase;

/**
 * Реестр типов: ядро спрашивает «что это за тип», а не перебирает 'post'/'page'.
 */
final class PostTypesTest extends TestCase
{
    protected function tearDown(): void
    {
        PostTypes::forget();
    }

    public function testKnownTypesAreLoaded(): void
    {
        $this->assertSame(['post', 'page', 'question'], array_keys(PostTypes::all()));
        $this->assertTrue(PostTypes::exists('question'));
        $this->assertFalse(PostTypes::exists('product'));
    }

    public function testAddressFollowsTypeRoute(): void
    {
        $this->assertSame('/privet', PostTypes::url('post', 'privet'));
        $this->assertSame('/o-bloge', PostTypes::url('page', 'o-bloge'));
        $this->assertSame('/questions/kak-nastroit', PostTypes::url('question', 'kak-nastroit'));
    }

    public function testFeedAndSearchFlags(): void
    {
        $this->assertTrue(PostTypes::inFeed('post'));
        $this->assertTrue(PostTypes::inFeed('question'));
        // В ленту попадают только публичные типы: вопрос по умолчанию скрыт.
        $this->assertNotContains('question', PostTypes::feedTypes());

        $this->assertTrue(PostTypes::inSearch('post'));
        $this->assertTrue(PostTypes::inSearch('question'));

        PostTypes::useTypes([
            'news' => PostTypes::normalizeType('news', ['public' => true, 'feed' => true]),
        ]);
        $this->assertSame(['news'], PostTypes::feedTypes());
    }

    public function testSitemapFlags(): void
    {
        $this->assertTrue(PostTypes::inSitemap('post'));
        $this->assertTrue(PostTypes::inSitemap('page'));
        $this->assertTrue(PostTypes::inSitemap('question'));
    }

    public function testCommentsForPostsAndQuestions(): void
    {
        $this->assertTrue(PostTypes::hasComments('post'));
        $this->assertFalse(PostTypes::hasComments('page'));
        $this->assertTrue(PostTypes::hasComments('question'));
        $this->assertSame(['post', 'question'], PostTypes::commentableTypes());
    }

    public function testCapabilityPerType(): void
    {
        $this->assertSame('content.edit', PostTypes::capability('post'));
        $this->assertSame('page.manage', PostTypes::capability('page'));
        $this->assertSame('content.edit', PostTypes::capability('question'));
        $this->assertSame('content.edit', PostTypes::capability('unknown'));
    }

    public function testAuthorCreateIsDeniedForPagesAndQuestions(): void
    {
        $this->assertTrue(PostTypes::allowsAuthorCreate('post'));
        $this->assertFalse(PostTypes::allowsAuthorCreate('page'));
        $this->assertFalse(PostTypes::allowsAuthorCreate('question'));
        $this->assertTrue((bool) PostTypes::normalizeType('x', [])['author_create']);
        $this->assertFalse((bool) PostTypes::normalizeType('x', ['author_create' => false])['author_create']);
    }

    public function testPriorityOrdersPostBeforePage(): void
    {
        // routable() читает настройку публичности из БД, поэтому порядок
        // проверяем по конфигу: post раньше page, page раньше question.
        $this->assertLessThan(PostTypes::get('page')['priority'], PostTypes::get('post')['priority']);
        $this->assertLessThan(PostTypes::get('question')['priority'], PostTypes::get('page')['priority']);
    }

    public function testQuestionIsPrivateByDefault(): void
    {
        $this->assertFalse((bool) PostTypes::get('question')['public']);
        $this->assertNull(PostTypes::get('question')['settings_flag']);
    }

    public function testModerationFlagIsOffByDefaultAndCanBeDeclared(): void
    {
        $this->assertFalse(PostTypes::moderation('post'));

        PostTypes::useTypes([
            'review' => PostTypes::normalizeType('review', [
                'route' => '/reviews/{slug}',
                'template' => 'blog/page',
                'moderation' => true,
            ]),
        ]);

        $this->assertTrue(PostTypes::moderation('review'));
        $this->assertTrue((bool) PostTypes::normalizeType('x', ['moderation' => '1'])['moderation']);
    }
}
