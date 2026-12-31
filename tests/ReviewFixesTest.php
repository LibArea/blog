<?php

declare(strict_types=1);

use App\Models\EntryContent;
use App\Services\Markdown\EditorJsToMarkdown;
use PHPUnit\Framework\TestCase;

/** Регрессии, найденные в обзоре 0.9.12. */
final class ReviewFixesTest extends TestCase
{
    public function testMarkdownUsesSafeCodeFences(): void
    {
        $converter = new EditorJsToMarkdown();

        $simple = $converter->convert((string) json_encode([
            'blocks' => [['type' => 'code', 'data' => ['code' => 'demo', 'language' => 'php']]],
        ], JSON_UNESCAPED_UNICODE));
        $this->assertSame("```php\ndemo\n```", $simple);

        $nested = $converter->convert((string) json_encode([
            'blocks' => [['type' => 'code', 'data' => ['code' => "a\n```\nb", 'language' => 'text']]],
        ], JSON_UNESCAPED_UNICODE));
        $this->assertStringStartsWith("````text\n", $nested);
        $this->assertStringEndsWith("\n````", $nested);
    }

    public function testMarkdownExportsGalleryAndPostLinkCard(): void
    {
        $converter = new EditorJsToMarkdown();
        $markdown = $converter->convert((string) json_encode([
            'blocks' => [
                ['type' => 'gallery', 'data' => ['images' => [
                    ['url' => '/uploads/one.jpg', 'alt' => 'Первое фото'],
                    ['url' => '/uploads/two.jpg', 'alt' => 'Второе фото'],
                ]]],
                ['type' => 'postLink', 'data' => [
                    'post_id' => 7,
                    'url' => '/interesting-post',
                    'title' => 'Интересная статья',
                    'excerpt' => 'Короткий анонс',
                ]],
            ],
        ], JSON_UNESCAPED_UNICODE));

        $this->assertStringContainsString("![Первое фото](/uploads/one.jpg)\n\n![Второе фото](/uploads/two.jpg)", $markdown);
        $this->assertStringContainsString('[Интересная статья](/interesting-post)', $markdown);
        $this->assertStringContainsString('Короткий анонс', $markdown);
    }

    public function testPlainTextReadsNestedListsAndTableCells(): void
    {
        $json = (string) json_encode([
            'blocks' => [
                [
                    'type' => 'list',
                    'data' => [
                        'style' => 'unordered',
                        'items' => [
                            ['content' => 'Outer item', 'items' => [['content' => 'Inner item']]],
                        ],
                    ],
                ],
                [
                    'type' => 'table',
                    'data' => ['content' => [['Table A', 'Table B']]],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);

        $text = EntryContent::plainText($json);

        $this->assertStringContainsString('Outer item', $text);
        $this->assertStringContainsString('Inner item', $text);
        $this->assertStringContainsString('Table A', $text);
        $this->assertStringContainsString('Table B', $text);
    }

    public function testPaidPostPreviewDoesNotLeakAutomaticExcerpt(): void
    {
        $post = [
            'excerpt' => '',
            'content_json' => '{"blocks":[{"type":"paragraph","data":{"text":"Секретный текст"}}]}',
            'price' => 1000,
        ];

        $this->assertSame('', EntryContent::cardExcerptHtml($post));

        $post['excerpt'] = 'Краткий анонс';
        $this->assertStringContainsString('Краткий анонс', EntryContent::cardExcerptHtml($post));
    }

    public function testMediumAndMinimalUseSharedPagerOnly(): void
    {
        $root = dirname(__DIR__);
        $this->assertFileExists($root . '/themes/_shared/blog/parts/pager.twig');

        foreach (['medium', 'minimal'] as $theme) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root . '/themes/' . $theme, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'twig') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                $this->assertStringNotContainsString(
                    "include 'blog/parts/pager.twig'",
                    $source,
                    $file->getPathname()
                );
            }
        }
    }
}
