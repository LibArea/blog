<?php

declare(strict_types=1);

use App\Models\EntryContent;
use App\Services\Content\InlineHtml;
use PHPUnit\Framework\TestCase;

/**
 * Разметка в анонсе: белый список тегов и обрезка без разрыва.
 */
final class InlineHtmlTest extends TestCase
{
    public function testAllowedTagsSurvive(): void
    {
        $this->assertSame(
            '<b>жирный</b> и <i>курсив</i>',
            InlineHtml::sanitize('<b>жирный</b> и <i>курсив</i>')
        );
    }

    public function testAttributesAreStripped(): void
    {
        $this->assertSame(
            '<b>текст</b>',
            InlineHtml::sanitize('<b onclick="alert(1)" style="color:red">текст</b>')
        );
    }

    public function testUnknownTagsAreDroppedButTheirTextKept(): void
    {
        $this->assertSame(
            'до опасно после',
            InlineHtml::sanitize('до <script>опасно</script> после')
        );
    }

    public function testLinksAreRemoved(): void
    {
        $this->assertSame('ссылка', InlineHtml::sanitize('<a href="javascript:alert(1)">ссылка</a>'));
    }

    public function testStrayAngleBracketIsEscaped(): void
    {
        $this->assertSame('a &lt; b', InlineHtml::sanitize('a < b'));
    }

    public function testEntitiesAreDecodedAndReescapedOnce(): void
    {
        $this->assertSame('хлеб &amp; соль', InlineHtml::sanitize('хлеб &amp; соль'));
    }

    public function testUnclosedTagsAreClosed(): void
    {
        $this->assertSame('<b>начало<i>и вложенное</i></b>', InlineHtml::sanitize('<b>начало<i>и вложенное'));
    }

    public function testShortExcerptIsUnchanged(): void
    {
        $this->assertSame('<b>Коротко</b> и ясно', InlineHtml::excerpt('<b>Коротко</b> и ясно', 170));
    }

    public function testExcerptClosesTagsAtCut(): void
    {
        $text = '<b>' . str_repeat('слово ', 60) . '</b>';
        $excerpt = InlineHtml::excerpt($text, 40);

        $this->assertStringStartsWith('<b>слово', $excerpt);
        $this->assertStringEndsWith('</b>…', $excerpt);
        $this->assertSame(substr_count($excerpt, '<b>'), substr_count($excerpt, '</b>'));
    }

    public function testExcerptCutsAtWordBoundary(): void
    {
        $excerpt = InlineHtml::excerpt('раз два три четыре пять шесть', 12);

        $this->assertSame('раз два три…', $excerpt);
    }

    public function testExcerptDoesNotSplitEntity(): void
    {
        $excerpt = InlineHtml::excerpt('хлеб &amp; соль и ещё немного текста для обрезки', 12);

        $this->assertStringContainsString('&amp;', $excerpt);
        $this->assertStringEndsWith('…', $excerpt);
        $this->assertDoesNotMatchRegularExpression('/&[a-z]*…$/u', $excerpt);
    }

    public function testPostExcerptHtmlKeepsFormattingFromEditor(): void
    {
        $json = (string) json_encode([
            'blocks' => [[
                'type' => 'paragraph',
                'data' => ['text' => '<b>EMOM</b> — это <i>Every Minute On the Minute</i>.'],
            ]],
        ], JSON_UNESCAPED_UNICODE);

        $html = EntryContent::cardExcerptHtml(['content_json' => $json]);

        $this->assertSame('<b>EMOM</b> — это <i>Every Minute On the Minute</i>.', $html);

        // Для description и API остаётся чистый текст без тегов.
        $this->assertStringNotContainsString('<b>', EntryContent::cardExcerpt(['content_json' => $json]));
    }
}
