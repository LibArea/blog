<?php

declare(strict_types=1);

use App\Bootstrap\ContainerFactory;
use App\Middlewares\AdminMiddleware;
use App\Services\Content\EntryTypes;
use App\Services\Content\EntryTypesService;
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

    private function types(): EntryTypesService
    {
        $service = ContainerFactory::getSingleton(EntryTypesService::class);
        if (!$service instanceof EntryTypesService) {
            throw new RuntimeException('EntryTypesService is not configured');
        }

        return $service;
    }

    private function capabilityForPath(string $adminPath): ?string
    {
        return AdminMiddleware::capabilityForPath($adminPath, $this->types());
    }

    public function testContentSectionsUseTypeCapability(): void
    {
        $this->assertSame(EntryTypes::capability('post'), $this->capabilityForPath('/entries'));
        $this->assertSame(EntryTypes::capability('post'), $this->capabilityForPath('/entries/26/edit'));
        $this->assertSame(EntryTypes::capability('page'), $this->capabilityForPath('/pages/create'));
        $this->assertSame(EntryTypes::capability('question'), $this->capabilityForPath('/questions'));
        $this->assertSame(EntryTypes::capability('question'), $this->capabilityForPath('/type/question/27/edit'));
    }

    public function testOtherSectionsKeepStaticCapability(): void
    {
        $this->assertSame('media.manage', $this->capabilityForPath('/media'));
        $this->assertSame('settings.manage', $this->capabilityForPath('/settings'));
        $this->assertSame('import.run', $this->capabilityForPath('/import'));
    }

    public function testUnknownPathHasNoCapability(): void
    {
        $this->assertNull($this->capabilityForPath('/reviews'));
        $this->assertNull($this->capabilityForPath('/'));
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

        $this->assertSame('settings.manage', $this->capabilityForPath('/entries/1/edit'));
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

        $this->assertSame('review.manage', $this->capabilityForPath('/reviews'));
        $this->assertSame('review.manage', $this->capabilityForPath('/reviews/42/edit'));
        $this->assertSame('review.manage', $this->capabilityForPath('/type/review'));
        $this->assertSame('review.manage', $this->capabilityForPath('/type/review/42/edit'));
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

        $this->assertNull($this->capabilityForPath('/notes'));
        $this->assertSame('content.edit', $this->capabilityForPath('/type/note'));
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

        $this->assertSame('content.edit', $this->capabilityForPath('/entries'));
        $this->assertSame('media.manage', $this->capabilityForPath('/media'));
        $this->assertSame('review.manage', $this->capabilityForPath('/reviews'));
    }
}
