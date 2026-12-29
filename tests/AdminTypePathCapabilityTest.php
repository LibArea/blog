<?php

declare(strict_types=1);

use App\Middlewares\AdminMiddleware;
use App\Services\Content\EntryTypes;
use PHPUnit\Framework\TestCase;

/**
 * Право на раздел админки берётся из типа записи, а не из константы.
 *
 * Тип может объявить своё право — тогда `/admin/entries`, `/admin/pages`
 * и `/admin/questions` закрываются им же.
 */
final class AdminTypePathCapabilityTest extends TestCase
{
    protected function tearDown(): void
    {
        EntryTypes::useTypes(null);
        EntryTypes::forget();
    }

    public function testContentSectionsUseTypeCapability(): void
    {
        $this->assertSame(EntryTypes::capability('post'), AdminMiddleware::capabilityForPath('/entries'));
        $this->assertSame(EntryTypes::capability('post'), AdminMiddleware::capabilityForPath('/entries/26/edit'));
        $this->assertSame(EntryTypes::capability('page'), AdminMiddleware::capabilityForPath('/pages/create'));
        $this->assertSame(EntryTypes::capability('question'), AdminMiddleware::capabilityForPath('/questions'));
        $this->assertSame(EntryTypes::capability('question'), AdminMiddleware::capabilityForPath('/type/question/27/edit'));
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
        EntryTypes::useTypes([
            'post' => EntryTypes::normalizeType('post', [
                'label' => 'type.post',
                'route' => '/{slug}',
                'template' => 'blog/post',
                'capability' => 'settings.manage',
            ]),
        ]);

        $this->assertSame('settings.manage', AdminMiddleware::capabilityForPath('/entries/1/edit'));
    }

    public function testCustomTypeAdminUrlUsesItsOwnCapability(): void
    {
        EntryTypes::useTypes([
            'review' => EntryTypes::normalizeType('review', [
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
        EntryTypes::useTypes([
            'note' => EntryTypes::normalizeType('note', [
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
        EntryTypes::useTypes([
            'post' => EntryTypes::normalizeType('post', [
                'label' => 'type.post',
                'route' => '/{slug}',
                'template' => 'blog/post',
                'capability' => 'content.edit',
                'admin_url' => '/admin/entries',
            ]),
            'review' => EntryTypes::normalizeType('review', [
                'label' => 'Отзывы',
                'route' => '/reviews/{slug}',
                'template' => 'blog/page',
                'capability' => 'review.manage',
                'admin_url' => '/admin/reviews',
            ]),
        ]);

        $this->assertSame('content.edit', AdminMiddleware::capabilityForPath('/entries'));
        $this->assertSame('media.manage', AdminMiddleware::capabilityForPath('/media'));
        $this->assertSame('review.manage', AdminMiddleware::capabilityForPath('/reviews'));
    }
}
