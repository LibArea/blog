<?php

declare(strict_types=1);

use App\Models\EntryContent;
use App\Services\Hooks\HookManager;
use App\Services\Seo\ListingSeo;
use PHPUnit\Framework\TestCase;

/**
 * Фильтры для SEO и анонсов: seo.description для описаний страниц
 * и post.excerpt для текста карточки.
 */
final class ExcerptSeoFilterTest extends TestCase
{
    protected function tearDown(): void
    {
        // Иначе подменённые хуки протекут в соседние тесты.
        EntryContent::useHooks(null);
        ListingSeo::useHooks(null);
    }

    public function testSeoDescriptionFilterChangesListingDescription(): void
    {
        $hooks = new HookManager();
        $hooks->addFilter('seo.description', static fn (string $value, array $context): string => $value . ' | ' . ($context['type'] ?? ''));
        ListingSeo::useHooks($hooks);

        $seo = ListingSeo::category(['name' => 'Разработка', 'description' => 'О веб-разработке'], 5);

        $this->assertSame('О веб-разработке | category', $seo['description']);
    }

    public function testSeoDescriptionFilterReceivesFallbackToo(): void
    {
        $hooks = new HookManager();
        $hooks->addFilter('seo.description', static fn (string $value): string => 'Плагин: ' . $value);
        ListingSeo::useHooks($hooks);

        $seo = ListingSeo::archive(3);

        $this->assertStringStartsWith('Плагин: ', $seo['description']);
    }

    public function testPostExcerptFilterChangesCardExcerpt(): void
    {
        $hooks = new HookManager();
        $hooks->addFilter('entry.excerpt', static fn (string $value, array $post): string => $value . ' — ' . (string) $post['title']);
        EntryContent::useHooks($hooks);

        $excerpt = EntryContent::cardExcerpt([
            'title' => 'Заметка',
            'excerpt' => 'Короткий анонс',
            'content_json' => '',
        ]);

        $this->assertSame('Короткий анонс — Заметка', $excerpt);
    }

    public function testPostExcerptFilterAppliesToGeneratedText(): void
    {
        $hooks = new HookManager();
        $hooks->addFilter('entry.excerpt', static fn (string $value): string => '[' . $value . ']');
        EntryContent::useHooks($hooks);

        $excerpt = EntryContent::cardExcerpt([
            'title' => 'Заметка',
            'excerpt' => '',
            'content_json' => (string) json_encode([
                'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Текст записи']]],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $this->assertSame('[Текст записи]', $excerpt);
    }

    public function testWithoutHooksEverythingStaysAsBefore(): void
    {
        EntryContent::useHooks(null);
        ListingSeo::useHooks(null);

        $seo = ListingSeo::category(['name' => 'Разработка', 'description' => 'О веб-разработке'], 5);
        $this->assertSame('О веб-разработке', $seo['description']);

        $excerpt = EntryContent::cardExcerpt(['title' => 'Заметка', 'excerpt' => 'Анонс', 'content_json' => '']);
        $this->assertSame('Анонс', $excerpt);
    }
}
