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
}
