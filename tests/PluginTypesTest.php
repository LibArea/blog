<?php

declare(strict_types=1);

use App\Services\Content\PluginTypes;
use PHPUnit\Framework\TestCase;

/**
 * Типы записей из плагинов: секция `types` манифеста.
 *
 * Проверяет загрузку файла и встроенного массива, отсев конфликтов и мусора.
 * Проверки идут через scan() с временной папкой, без реальных плагинов сайта.
 */
final class PluginTypesTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gigatool/plugin-types-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($this->dir);
        }
    }

    /**
     * @param array<string, mixed> $manifest
     * @param array<string, mixed>|null $types содержимое файла типов
     */
    private function plugin(string $slug, array $manifest, ?array $types = null, ?string $typesFile = 'types.php'): void
    {
        $dir = $this->dir . '/' . $slug;
        mkdir($dir, 0777, true);

        if ($typesFile !== null) {
            $manifest['types'] = $typesFile;
            file_put_contents(
                $dir . '/' . $typesFile,
                "<?php\n\nreturn " . var_export($types ?? [], true) . ";\n"
            );
        }

        file_put_contents($dir . '/plugin.json', json_encode($manifest, JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string, array<string, mixed>> */
    private function types(string $slug, array $types, array $existing = []): array
    {
        $this->plugin($slug, ['name' => $slug], $types);

        return PluginTypes::scan($this->dir, $existing);
    }

    public function testTypeFromFileIsLoadedWithDefaults(): void
    {
        $types = $this->types('reviews', [
            'review' => [
                'label' => 'Отзывы',
                'route' => '/reviews/{slug}',
                'list_route' => '/reviews',
                'template' => '@plugin-reviews/post',
                'list_template' => '@plugin-reviews/index',
                'public' => true,
                'fields' => [
                    'rating' => ['type' => 'int', 'label' => 'Оценка'],
                ],
            ],
        ]);

        $this->assertArrayHasKey('review', $types);
        $this->assertTrue($types['review']['public']);
        $this->assertFalse($types['review']['feed']);
        $this->assertSame('content.edit', $types['review']['capability']);
        $this->assertSame(100, $types['review']['priority']);
        $this->assertSame('/reviews/{slug}', $types['review']['route']);
    }

    public function testInlineTypesSectionIsAccepted(): void
    {
        $this->plugin('reviews', [
            'name' => 'reviews',
            'types' => [
                'review' => [
                    'label' => 'Отзывы',
                    'route' => '/reviews/{slug}',
                    'template' => 'blog/page',
                ],
            ],
        ], null, null);

        $types = PluginTypes::scan($this->dir);

        $this->assertArrayHasKey('review', $types);
    }

    public function testDisabledPluginIsSkipped(): void
    {
        $this->plugin('reviews', ['name' => 'reviews'], [
            'review' => ['label' => 'Отзывы', 'template' => 'blog/page'],
        ]);
        $this->plugin('off', ['name' => 'off'], [
            'note' => ['label' => 'Заметки', 'template' => 'blog/page'],
        ]);

        $types = PluginTypes::scan($this->dir, [], ['reviews' => true]);

        $this->assertArrayHasKey('review', $types);
        $this->assertArrayNotHasKey('note', $types);
    }

    public function testTypeCannotShadowExistingType(): void
    {
        $this->plugin('reviews', ['name' => 'reviews'], [
            'page' => ['label' => 'Чужая страница', 'template' => 'blog/page'],
        ]);

        $types = PluginTypes::scan($this->dir, ['page' => ['route' => '/{slug}']]);

        $this->assertSame([], $types);
        $this->assertStringContainsString('уже объявлен', implode("\n", PluginTypes::errors()));
    }

    public function testSecondPluginWithSameTypeNameIsRejected(): void
    {
        $this->plugin('one', ['name' => 'one'], [
            'review' => ['label' => 'Отзывы', 'route' => '/one/{slug}', 'template' => 'blog/page'],
        ]);
        $this->plugin('two', ['name' => 'two'], [
            'review' => ['label' => 'Отзывы', 'route' => '/two/{slug}', 'template' => 'blog/page'],
        ]);

        $types = PluginTypes::scan($this->dir);

        $this->assertSame('/one/{slug}', $types['review']['route']);
        $this->assertStringContainsString('уже объявлен', implode("\n", PluginTypes::errors()));
    }

    public function testRouteCannotRepeatAnotherTypeRoute(): void
    {
        $this->plugin('reviews', ['name' => 'reviews'], [
            'review' => ['label' => 'Отзывы', 'route' => '/questions/{slug}', 'template' => 'blog/page'],
        ]);

        $types = PluginTypes::scan($this->dir, ['question' => ['route' => '/questions/{slug}']]);

        $this->assertSame([], $types);
        $this->assertStringContainsString('уже занят', implode("\n", PluginTypes::errors()));
    }

    public function testBrokenDefinitionsAreRejected(): void
    {
        $this->plugin('bad', ['name' => 'bad'], [
            'Bad-Name' => ['label' => 'Кривое имя', 'template' => 'blog/page'],
            'no_label' => ['label' => '', 'template' => 'blog/page'],
            'no_template' => ['label' => 'Без шаблона'],
            'bad_route' => ['label' => 'Без slug', 'route' => '/bad/', 'template' => 'blog/page'],
            'bad_admin' => ['label' => 'Чужой раздел', 'admin_url' => 'https://example.com', 'template' => 'blog/page'],
        ]);

        $types = PluginTypes::scan($this->dir);

        $this->assertSame([], $types);
        $errors = implode("\n", PluginTypes::errors());
        $this->assertStringContainsString('некорректное имя', $errors);
        $this->assertStringContainsString('нет label', $errors);
        $this->assertStringContainsString('нет шаблона', $errors);
        $this->assertStringContainsString('{slug}', $errors);
        $this->assertStringContainsString('/admin', $errors);
    }

    public function testUnknownCapabilityFallsBackToContentEdit(): void
    {
        $types = $this->types('reviews', [
            'review' => [
                'label' => 'Отзывы',
                'template' => 'blog/page',
                'capability' => 'review.manage',
            ],
        ]);

        $this->assertSame('content.edit', $types['review']['capability']);
        $this->assertStringContainsString('config/capabilities.php', implode("\n", PluginTypes::errors()));
    }

    public function testTypesFileOutsidePluginIsRejected(): void
    {
        $this->plugin('reviews', ['name' => 'reviews', 'types' => '../../outside.php'], null, null);

        $types = PluginTypes::scan($this->dir);

        $this->assertSame([], $types);
        $this->assertStringContainsString('не найден', implode("\n", PluginTypes::errors()));
    }
}
