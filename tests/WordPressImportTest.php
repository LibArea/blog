<?php

declare(strict_types=1);

use App\Services\Content\EditorJsSanitizer;
use App\Services\Hooks\HookManager;
use App\Services\Import\WordPressHtml;
use App\Services\Import\WordPressWxr;
use PHPUnit\Framework\TestCase;

final class WordPressImportTest extends TestCase
{
    private function html(): WordPressHtml
    {
        return new WordPressHtml(new EditorJsSanitizer(new HookManager()));
    }

    private function xml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<rss xmlns:wp="http://wordpress.org/export/1.2/"'
            . ' xmlns:content="http://purl.org/rss/1.0/modules/content/"'
            . ' xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/"'
            . ' xmlns:dc="http://purl.org/dc/elements/1.1/">'
            . '<channel><title>Старый блог</title>'
            . '<wp:category><wp:category_nicename>news</wp:category_nicename>'
            . '<wp:cat_name><![CDATA[Новости]]></wp:cat_name></wp:category>'
            . '<wp:tag><wp:tag_slug>php</wp:tag_slug><wp:tag_name><![CDATA[PHP]]></wp:tag_name></wp:tag>'
            . '<item><title>Привет</title><dc:creator>admin</dc:creator>'
            . '<content:encoded><![CDATA[<h2>Заголовок</h2><p>Абзац <strong>жирный</strong>.</p>'
            . '<ul><li>Один</li><li>Два<ul><li>Вложенный</li></ul></li></ul>'
            . '<blockquote>Цитата<cite>Автор</cite></blockquote><pre><code>&lt;?php echo 1;</code></pre>'
            . '<img src="https://example.com/a.jpg" alt="Фото">'
            . '<table><tr><th>A</th></tr><tr><td>1</td></tr></table><hr>]]></content:encoded>'
            . '<excerpt:encoded><![CDATA[Кратко]]></excerpt:encoded>'
            . '<wp:post_id>1</wp:post_id><wp:post_date>2024-01-02 03:04:05</wp:post_date>'
            . '<wp:post_name>privet</wp:post_name><wp:status>publish</wp:status>'
            . '<wp:post_type>post</wp:post_type>'
            . '<category domain="category" nicename="news"><![CDATA[Новости]]></category>'
            . '<category domain="post_tag" nicename="php"><![CDATA[PHP]]></category>'
            . '<wp:comment><wp:comment_id>7</wp:comment_id>'
            . '<wp:comment_author><![CDATA[Вася]]></wp:comment_author>'
            . '<wp:comment_author_email>vasya@example.com</wp:comment_author_email>'
            . '<wp:comment_content><![CDATA[Первый]]></wp:comment_content>'
            . '<wp:comment_approved><![CDATA[1]]></wp:comment_approved>'
            . '<wp:comment_parent>0</wp:comment_parent></wp:comment>'
            . '</item></channel></rss>';
    }

    public function testParsesChannelTermsAndPost(): void
    {
        $data = WordPressWxr::parse($this->xml());

        $this->assertSame('Старый блог', $data['site']);
        $this->assertSame(['news' => 'Новости'], $data['categories']);
        $this->assertSame(['php' => 'PHP'], $data['tags']);
        $this->assertCount(1, $data['posts']);

        $post = $data['posts'][0];
        $this->assertSame('Привет', $post['title']);
        $this->assertSame('privet', $post['slug']);
        $this->assertSame('publish', $post['status']);
        $this->assertSame('post', $post['type']);
        $this->assertSame('admin', $post['author']);
        $this->assertSame(['news' => 'Новости'], $post['categories']);
        $this->assertSame(['php' => 'PHP'], $post['tags']);
        $this->assertCount(1, $post['comments']);
        $this->assertSame('1', $post['comments'][0]['approved']);
    }

    public function testSkipsAttachmentsAndNavigationItems(): void
    {
        $xml = str_replace('<wp:post_type>post</wp:post_type>', '<wp:post_type>attachment</wp:post_type>', $this->xml());

        $this->assertSame([], WordPressWxr::parse($xml)['posts']);
    }

    public function testRejectsDoctype(): void
    {
        $this->expectException(RuntimeException::class);

        WordPressWxr::parse('<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><rss><channel/></rss>');
    }

    public function testHtmlProducesExpectedBlocks(): void
    {
        $blocks = $this->html()->blocks('<h2>Заголовок</h2><p>Абзац <strong>жирный</strong>.</p>'
            . '<ul><li>Один</li><li>Два</li></ul><blockquote>Цитата<cite>Автор</cite></blockquote>'
            . '<pre><code>echo 1;</code></pre><img src="https://example.com/a.jpg" alt="Фото">'
            . '<table><tr><th>A</th></tr><tr><td>1</td></tr></table><hr>');

        $this->assertSame(
            ['header', 'paragraph', 'list', 'quote', 'code', 'image', 'table', 'delimiter'],
            array_column($blocks, 'type')
        );
        $this->assertSame(2, $blocks[0]['data']['level']);
        $this->assertSame('ordered' === $blocks[2]['data']['style'] ? 'ordered' : 'unordered', $blocks[2]['data']['style']);
        $this->assertSame('Автор', $blocks[3]['data']['caption']);
        $this->assertSame('Фото', $blocks[5]['data']['caption']);
        $this->assertTrue($blocks[6]['data']['withHeadings']);
    }

    public function testNestedListBecomesChildItems(): void
    {
        $blocks = $this->html()->blocks('<ul><li>Один<ul><li>Вложенный</li></ul></li></ul>');

        $this->assertCount(1, $blocks);
        $this->assertSame('list', $blocks[0]['type']);
        $items = $blocks[0]['data']['items'];
        $this->assertSame('Один', $items[0]['content']);
        $this->assertSame('Вложенный', $items[0]['items'][0]['content']);
    }

    public function testInlineMarkupSurvives(): void
    {
        $blocks = $this->html()->blocks('<p>Текст со <a href="https://example.com">ссылкой</a>.</p>');

        $this->assertCount(1, $blocks);
        $this->assertStringContainsString('<a href="https://example.com">ссылкой</a>', $blocks[0]['data']['text']);
    }

    public function testToEditorJsonIsSanitizedJson(): void
    {
        $json = $this->html()->toEditorJson('<p>Обычный текст</p>');

        $this->assertIsString($json);
        $data = json_decode((string) $json, true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('blocks', $data);
        $this->assertSame('paragraph', $data['blocks'][0]['type']);
    }

    public function testEmptyHtmlGivesNullJson(): void
    {
        $this->assertNull($this->html()->toEditorJson('   '));
    }
}
