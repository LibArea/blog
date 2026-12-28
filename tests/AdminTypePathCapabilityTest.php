<?php

declare(strict_types=1);

use App\Middlewares\AdminMiddleware;
use App\Services\Content\PostTypes;
use PHPUnit\Framework\TestCase;

/**
 * Право на раздел админки берётся из типа записи, а не из константы.
 *
 * Тип может объявить своё право — тогда `/admin/posts`, `/admin/pages`
 * и `/admin/questions` закрываются им же.
 */
final class AdminTypePathCapabilityTest extends TestCase
{
    protected function tearDown(): void
    {
        PostTypes::useTypes(null);
        PostTypes::forget();
    }

    public function testContentSectionsUseTypeCapability(): void
    {
        $this->assertSame(PostTypes::capability('post'), AdminMiddleware::capabilityForPath('/posts'));
        $this->assertSame(PostTypes::capability('post'), AdminMiddleware::capabilityForPath('/posts/26/edit'));
        $this->assertSame(PostTypes::capability('page'), AdminMiddleware::capabilityForPath('/pages/create'));
        $this->assertSame(PostTypes::capability('question'), AdminMiddleware::capabilityForPath('/questions'));
        $this->assertSame(PostTypes::capability('question'), AdminMiddleware::capabilityForPath('/type/question/27/edit'));
    }

    public function testOtherSectionsKeepStaticCapability(): void
    {
        $this->assertSame('media.manage', AdminMiddleware::capabilityForPath('/media'));
        $this->assertSame('settings.manage', AdminMiddleware::capabilityForPath('/settings'));
        $this->assertSame('import.run', AdminMiddleware::capabilityForPath('/import'));
    }

    public function testUnknownPathHasNoCapability(): void
    {
        $this->assertNull(AdminMiddleware::capabilityForPath('/reviews'));
        $this->assertNull(AdminMiddleware::capabilityForPath('/'));
    }

    public function testDeclaredTypeCapabilityReplacesDefault(): void
    {
        PostTypes::useTypes([
            'post' => PostTypes::normalizeType('post', [
                'label' => 'type.post',
                'route' => '/{slug}',
                'template' => 'blog/post',
                'capability' => 'settings.manage',
            ]),
        ]);

        $this->assertSame('settings.manage', AdminMiddleware::capabilityForPath('/posts/1/edit'));
    }

    public function testCustomTypeAdminUrlUsesItsOwnCapability(): void
    {
        PostTypes::useTypes([
            'review' => PostTypes::normalizeType('review', [
                'label' => 'Отзывы',
                'route' => '/reviews/{slug}',
                'template' => 'blog/page',
                'capability' => 'review.manage',
                'admin_url' => '/admin/reviews',
            ]),
        ]);

        $this->assertSame('review.manage', AdminMiddleware::capabilityForPath('/reviews'));
        $this->assertSame('review.manage', AdminMiddleware::capabilityForPath('/reviews/42/edit'));
        $this->assertSame('review.manage', AdminMiddleware::capabilityForPath('/type/review'));
        $this->assertSame('review.manage', AdminMiddleware::capabilityForPath('/type/review/42/edit'));
    }

    public function testCustomTypeWithoutAdminUrlHasNoOwnPath(): void
    {
        PostTypes::useTypes([
            'note' => PostTypes::normalizeType('note', [
                'label' => 'Заметки',
                'route' => '/notes/{slug}',
                'template' => 'blog/page',
                'capability' => 'content.edit',
            ]),
        ]);

        $this->assertNull(AdminMiddleware::capabilityForPath('/notes'));
        $this->assertSame('content.edit', AdminMiddleware::capabilityForPath('/type/note'));
    }

    public function testCustomTypeDoesNotBreakBuiltinAndStaticPaths(): void
    {
        PostTypes::useTypes([
            'post' => PostTypes::normalizeType('post', [
                'label' => 'type.post',
                'route' => '/{slug}',
                'template' => 'blog/post',
                'capability' => 'content.edit',
                'admin_url' => '/admin/posts',
            ]),
            'review' => PostTypes::normalizeType('review', [
                'label' => 'Отзывы',
                'route' => '/reviews/{slug}',
                'template' => 'blog/page',
                'capability' => 'review.manage',
                'admin_url' => '/admin/reviews',
            ]),
        ]);

        $this->assertSame('content.edit', AdminMiddleware::capabilityForPath('/posts'));
        $this->assertSame('media.manage', AdminMiddleware::capabilityForPath('/media'));
        $this->assertSame('review.manage', AdminMiddleware::capabilityForPath('/reviews'));
    }
}
