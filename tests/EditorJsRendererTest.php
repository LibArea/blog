<?php

declare(strict_types=1);

use App\Services\EditorJsRenderer;
use PHPUnit\Framework\TestCase;

final class EditorJsRendererTest extends TestCase
{
    private function json(array $blocks): string
    {
        return (string) json_encode(['time' => 0, 'blocks' => $blocks], JSON_UNESCAPED_UNICODE);
    }

    public function testRendersParagraph(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'paragraph', 'data' => ['text' => 'Привет']],
        ]));

        $this->assertSame('<p>Привет</p>', $html);
    }

    public function testRendersPostLinkCard(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'postLink', 'data' => [
                'post_id' => 7,
                'url' => '/interesting-post',
                'title' => 'Интересная <статья>',
                'excerpt' => 'Короткий анонс',
                'image' => '/uploads/cover-640.webp',
            ]],
        ]));

        $this->assertStringContainsString('class="post-link-card"', $html);
        $this->assertStringContainsString('href="/interesting-post"', $html);
        $this->assertStringContainsString('src="/uploads/cover-640.webp"', $html);
        $this->assertStringContainsString('Интересная &lt;статья&gt;', $html);
        $this->assertStringContainsString('Короткий анонс', $html);
    }

    public function testRendersPostLinkCardWithoutImage(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'postLink', 'data' => [
                'post_id' => 7,
                'url' => '/without-cover',
                'title' => 'Без обложки',
            ]],
        ]));

        $this->assertStringContainsString('class="post-link-card"', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('post-link-card__excerpt', $html);
    }

    public function testDropsPostLinkCardWithDangerousUrl(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'postLink', 'data' => [
                'post_id' => 7,
                'url' => 'javascript:alert(1)',
                'title' => 'Плохая ссылка',
            ]],
        ]));

        $this->assertSame('', $html);
    }

    public function testDropsRawBlock(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'raw', 'data' => ['html' => '<script>alert(1)</script>']],
        ]));

        $this->assertSame('', $html);
    }

    public function testStripsScriptFromInlineText(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'paragraph', 'data' => ['text' => 'Привет <script>alert(1)</script>']],
        ]));

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('</script', $html);
    }

    public function testKeepsAllowedInlineTags(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'paragraph', 'data' => ['text' => 'Это <b>важно</b>']],
        ]));

        $this->assertSame('<p>Это <b>важно</b></p>', $html);
    }

    public function testDropsJavascriptLink(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'paragraph', 'data' => ['text' => '<a href="javascript:alert(1)">клик</a>']],
        ]));

        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('клик', $html);
    }

    public function testEscapesPlainText(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'paragraph', 'data' => ['text' => '5 < 6 & "кавычки"']],
        ]));

        $this->assertStringContainsString('&lt;', $html);
        $this->assertStringContainsString('&amp;', $html);
    }

    public function testHeadingAnchorsMatchTableOfContents(): void
    {
        $json = $this->json([
            ['type' => 'header', 'data' => ['level' => 2, 'text' => 'Первый']],
            ['type' => 'paragraph', 'data' => ['text' => 'текст']],
            ['type' => 'header', 'data' => ['level' => 3, 'text' => 'Второй']],
        ]);

        $renderer = new EditorJsRenderer();
        $html = $renderer->render($json);
        $toc = $renderer->headings($json);

        $this->assertStringContainsString('id="sec-1"', $html);
        $this->assertStringContainsString('id="sec-2"', $html);
        $this->assertCount(2, $toc);
        $this->assertSame(['sec-1', 'sec-2'], array_column($toc, 'anchor'));
        $this->assertSame([2, 3], array_column($toc, 'level'));
        $this->assertSame('Второй', $toc[1]['text']);
    }

    public function testHeadingsSkipEmptyButKeepNumbering(): void
    {
        $json = $this->json([
            ['type' => 'header', 'data' => ['level' => 2, 'text' => '']],
            ['type' => 'header', 'data' => ['level' => 2, 'text' => 'Второй']],
        ]);

        $toc = (new EditorJsRenderer())->headings($json);

        $this->assertCount(1, $toc);
        $this->assertSame('sec-2', $toc[0]['anchor']);
    }

    public function testInvalidJsonGivesNothing(): void
    {
        $this->assertSame('', (new EditorJsRenderer())->render('{oops'));
        $this->assertSame([], (new EditorJsRenderer())->headings('{oops'));
    }

    /**
     * Набор «фаззинг»-проверок: опасные строки в любом месте блока
     * не должны попадать в HTML как разметка или скрипт.
     */
    public static function dangerousProvider(): array
    {
        return [
            'script в тексте' => [['type' => 'paragraph', 'data' => ['text' => '<script>alert(1)</script>']]],
            'img с onerror' => [['type' => 'paragraph', 'data' => ['text' => '<img src=x onerror=alert(1)>']]],
            'ссылка javascript:' => [['type' => 'paragraph', 'data' => ['text' => '<a href="javascript:alert(1)">x</a>']]],
            'подпись с кавычкой' => [['type' => 'image', 'data' => ['file' => ['url' => '/uploads/a.webp'], 'caption' => '" onmouseover="alert(1)']]],
            'закрытие script в подписи' => [['type' => 'image', 'data' => ['file' => ['url' => '/uploads/a.webp'], 'caption' => '</script><script>alert(1)</script>']]],
            'кавычка в url картинки' => [['type' => 'image', 'data' => ['file' => ['url' => 'https://e.com/a.png" onerror="alert(1)'], 'caption' => 'c']]],
            'кавычка в url галереи' => [['type' => 'gallery', 'data' => ['images' => [['url' => 'https://e.com/a.webp" onerror="alert(1)']]]]],
            'галерея с javascript:' => [['type' => 'gallery', 'data' => ['images' => [['url' => 'javascript:alert(1)']]]]],
            'ссылка data:' => [['type' => 'linkTool', 'data' => ['link' => 'data:text/html;base64,PHNjcmlwdD4=']]],
            'svg в тексте' => [['type' => 'paragraph', 'data' => ['text' => '<svg onload=alert(1)>']]],
            'таблица со скриптом' => [['type' => 'table', 'data' => ['content' => [['<script>alert(1)</script>']]]]],
            'список со скриптом' => [['type' => 'list', 'data' => ['style' => 'unordered', 'items' => ['<script>alert(1)</script>']]]],
        ];
    }

    /**
     * @dataProvider dangerousProvider
     */
    public function testDangerousPayloadsStayInert(array $block): void
    {
        $html = (new EditorJsRenderer())->render($this->json([$block]));

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<svg', $html);

        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
        libxml_clear_errors();

        $xpath = new DOMXPath($dom);

        foreach (['//script', '//svg', '//iframe', '//object', '//embed'] as $query) {
            $this->assertSame(0, $xpath->query($query)->length, 'Найден опасный элемент: ' . $query);
        }

        foreach ($xpath->query('//*[@*]') as $element) {
            foreach ($element->attributes as $attribute) {
                $name = strtolower($attribute->name);
                $value = strtolower(trim((string) $attribute->value));

                $this->assertStringStartsNotWith('on', $name, 'Атрибут-обработчик: ' . $name);

                if (in_array($name, ['href', 'src', 'action'], true)) {
                    $this->assertStringStartsNotWith('javascript:', $value);
                    $this->assertStringStartsNotWith('data:', $value);
                }
            }
        }
    }

    public function testDecodesNbspEntityInPlainText(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'paragraph', 'data' => ['text' => 'Первый&nbsp;второй']],
        ]));

        $this->assertStringNotContainsString('&amp;nbsp;', $html);
        $this->assertStringContainsString('Первый' . "\u{00A0}" . 'второй', $html);
    }

    public function testDoesNotDoubleEscapeAmpersandEntity(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'paragraph', 'data' => ['text' => 'A &amp; B']],
        ]));

        $this->assertSame('<p>A &amp; B</p>', $html);
    }

    public function testRendersCodeBlockWithLanguageAndCopyButton(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'code', 'data' => ['code' => "<?php\necho 1;", 'language' => 'PHP']],
        ]));

        $this->assertStringContainsString('class="code-block"', $html);
        $this->assertStringContainsString('class="language-php"', $html);
        $this->assertStringContainsString('data-code-copy', $html);
        $this->assertStringContainsString('&lt;?php', $html);
        $this->assertStringNotContainsString('<?php', $html);
    }

    public function testCodeBlockIgnoresUnsafeLanguage(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'code', 'data' => ['code' => 'echo 1;', 'language' => '"><script>']],
        ]));

        $this->assertStringNotContainsString('class="language-', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('code-block__copy', $html);
    }

    public function testRendersEmbedIframe(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'embed', 'data' => ['url' => 'https://youtu.be/dQw4w9WgXcQ']],
        ]));

        $this->assertStringContainsString('class="embed embed--youtube embed--ratio-16x9"', $html);
        $this->assertStringContainsString('src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"', $html);
        $this->assertStringContainsString('title="YouTube"', $html);
        $this->assertStringContainsString('allowfullscreen', $html);
    }

    public function testEmbedFallsBackToLinkForUnsupportedUrl(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'embed', 'data' => ['url' => 'https://example.com/video/1']],
        ]));

        $this->assertStringContainsString('class="embed-fallback"', $html);
        $this->assertStringContainsString('href="https://example.com/video/1"', $html);
        $this->assertStringNotContainsString('<iframe', $html);
    }

    public function testDropsEmbedWithDangerousUrl(): void
    {
        $html = (new EditorJsRenderer())->render($this->json([
            ['type' => 'embed', 'data' => ['url' => 'javascript:alert(1)']],
        ]));

        $this->assertSame('', $html);
    }
}
