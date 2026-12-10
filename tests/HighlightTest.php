<?php

declare(strict_types=1);

use App\Services\Themes\MyBlogTwigExtension;
use PHPUnit\Framework\TestCase;

final class HighlightTest extends TestCase
{
    public function testWrapsMatchInMark(): void
    {
        $this->assertSame(
            '<mark>HLEB2</mark> — фреймворк',
            MyBlogTwigExtension::highlight('HLEB2 — фреймворк', 'hleb2')
        );
    }

    public function testKeepsOriginalCase(): void
    {
        $this->assertSame('<mark>Hleb2</mark>', MyBlogTwigExtension::highlight('Hleb2', 'HLEB2'));
    }

    public function testEscapesHtml(): void
    {
        $this->assertSame('&lt;b&gt;жирный&lt;/b&gt;', MyBlogTwigExtension::highlight('<b>жирный</b>', ''));
    }

    public function testEscapesHtmlAroundMatch(): void
    {
        $this->assertSame(
            '&lt;b&gt;<mark>HLEB2</mark>&lt;/b&gt;',
            MyBlogTwigExtension::highlight('<b>HLEB2</b>', 'HLEB2')
        );
    }

    public function testIgnoresSingleCharacterWords(): void
    {
        $this->assertStringNotContainsString('<mark>', MyBlogTwigExtension::highlight('а б в', 'а б в'));
    }

    public function testEmptyTextIsSafe(): void
    {
        $this->assertSame('', MyBlogTwigExtension::highlight(null, 'HLEB2'));
    }
}
