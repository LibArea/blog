<?php

declare(strict_types=1);

use App\Services\Admin\TypeFields;
use App\Services\Content\PostTypes;
use PHPUnit\Framework\TestCase;

/**
 * Контракт типа записи.
 *
 * Тест фиксирует, что ядро обязано делать с любым объявленным типом:
 * строить адрес, отдавать шаблон, право, поля и участвовать в выдаче
 * по флагам. Если добавление типа потребует правок в контроллерах,
 * этот тест — первое место, где расхождение станет видно.
 */
final class PostTypeContractTest extends TestCase
{
    protected function tearDown(): void
    {
        PostTypes::useTypes(null);
        PostTypes::forget();
    }

    public function testEveryConfiguredTypeHasRequiredKeys(): void
    {
        foreach (PostTypes::all() as $type => $config) {
            $this->assertNotSame('', (string) ($config['route'] ?? ''), $type . ': нет адреса');
            $this->assertStringStartsWith('/', (string) $config['route'], $type . ': адрес должен начинаться с /');
            $this->assertNotSame('', (string) ($config['template'] ?? ''), $type . ': нет шаблона');
            $this->assertNotSame('', (string) ($config['capability'] ?? ''), $type . ': нет права');
            $this->assertIsInt($config['priority'], $type . ': priority должен быть числом');
        }
    }

    public function testTemplatesExistInBaseTheme(): void
    {
        $theme = dirname(__DIR__) . '/themes/default';

        foreach (PostTypes::all() as $type => $config) {
            $template = (string) ($config['template'] ?? '');
            $this->assertFileExists($theme . '/' . $template . '.twig', $type . ': шаблон ' . $template . ' не найден');

            $list = (string) ($config['list_template'] ?? '');
            if ($list !== '') {
                $this->assertFileExists($theme . '/' . $list . '.twig', $type . ': шаблон списка ' . $list . ' не найден');
            }
        }
    }

    public function testEveryTypeCapabilityIsDeclared(): void
    {
        $known = \App\Services\Security\Gate::known();

        foreach (PostTypes::all() as $type => $config) {
            $capability = (string) ($config['capability'] ?? '');
            $this->assertNotSame('', $capability, $type . ': пустое право');
            $this->assertContains($capability, $known, $type . ': право не объявлено в config/capabilities.php');
        }
    }

    public function testTypeCanDeclareOwnCapability(): void
    {
        PostTypes::useTypes([
            'review' => PostTypes::normalizeType('review', [
                'label' => 'Отзывы',
                'route' => '/reviews/{slug}',
                'template' => 'blog/page',
                'capability' => 'content.edit',
            ]),
        ]);

        $this->assertSame('content.edit', PostTypes::capability('review'));
        $this->assertSame('content.edit', PostTypes::capability('missing'));
    }
    public function testFixtureTypeBehavesLikeAnyOther(): void
    {
        PostTypes::useTypes([
            'fixture' => [
                'label' => 'type.fixture',
                'public' => true,
                'route' => '/fixture/{slug}',
                'list_route' => '/fixture',
                'template' => 'blog/page',
                'list_template' => null,
                'feed' => false,
                'search' => true,
                'sitemap' => true,
                'comments' => false,
                'capability' => 'content.edit',
                'admin_url' => '/admin/fixture',
                'priority' => 40,
                'fields' => [
                    'fixture_note' => ['type' => 'string', 'label' => 'Заметка'],
                ],
            ],
        ]);

        $this->assertTrue(PostTypes::exists('fixture'));
        $this->assertSame('/fixture/test', PostTypes::url('fixture', 'test'));
        $this->assertSame('blog/page', PostTypes::template('fixture'));
        $this->assertSame('content.edit', PostTypes::capability('fixture'));
        $this->assertTrue(PostTypes::inSearch('fixture'));
        $this->assertTrue(PostTypes::inSitemap('fixture'));
        $this->assertFalse(PostTypes::inFeed('fixture'));
        $this->assertFalse(PostTypes::hasComments('fixture'));
        $this->assertArrayHasKey('fixture_note', PostTypes::fields('fixture'));
        $this->assertSame('Заметка', TypeFields::cast('string', ' Заметка '));
    }

    public function testUnknownTypeIsNeverPublic(): void
    {
        $this->assertSame([], PostTypes::fields('missing'));
        $this->assertNull(PostTypes::template('missing'));
        $this->assertFalse(PostTypes::inSearch('missing'));
        $this->assertSame('/slug', PostTypes::url('missing', 'slug'));
    }
}
