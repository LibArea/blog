<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Кнопка «Наверх» на странице статьи: партиал, разметка тем, стили и скрипт.
 */
final class BackToTopTest extends TestCase
{
    public function testPartialAndIconArePresent(): void
    {
        $root = dirname(__DIR__);
        $partial = (string) file_get_contents($root . '/themes/default/blog/parts/back-to-top.twig');
        $this->assertStringContainsString('data-back-to-top', $partial);
        $this->assertStringContainsString('post.back_to_top', $partial);
        $this->assertStringContainsString("name: 'arrow-up'", $partial);

        $icon = (string) file_get_contents($root . '/themes/default/blog/parts/icon.twig');
        $this->assertStringContainsString("name == 'arrow-up'", $icon);
    }

    public function testArticleTemplatesIncludeBackToTop(): void
    {
        $root = dirname(__DIR__);
        $templates = [
            'themes/default/blog/post.twig',
            'themes/default/blog/record.twig',
            'themes/minimal/blog/post.twig',
            'themes/notebook/blog/post.twig',
            'themes/habra/blog/record.twig',
            'themes/journal/blog/record.twig',
        ];

        foreach ($templates as $template) {
            $html = (string) file_get_contents($root . '/' . $template);
            $this->assertStringContainsString("include 'blog/parts/back-to-top.twig'", $html, $template);
        }
    }

    public function testBackToTopIsHiddenUntilWideScreenAndScroll(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__) . '/public/assets/css/public-base.css');

        $this->assertStringContainsString('.back-to-top {', $css);
        $this->assertStringContainsString('display: none;', $css);
        $this->assertStringContainsString('@media (min-width: 1280px)', $css);
        $this->assertStringContainsString('.back-to-top { display: inline-flex; }', $css);
        $this->assertStringContainsString('.back-to-top.is-visible', $css);
        $this->assertStringContainsString('.back-to-top,', $css);
        $this->assertDoesNotMatchRegularExpression('/\.back-to-top[^{]*\{[^}]*!important/', $css);
    }

    public function testThemeScriptShowsButtonAfterScrollAndScrollsToTop(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/theme.js');

        $this->assertStringContainsString('function initBackToTop()', $js);
        $this->assertStringContainsString("querySelector('[data-back-to-top]')", $js);
        $this->assertStringContainsString('window.scrollY > threshold', $js);
        $this->assertStringContainsString("window.scrollTo({ top: 0", $js);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $js);
        $this->assertStringContainsString('initBackToTop();', $js);
    }

    public function testBackToTopLabelIsTranslated(): void
    {
        $ru = require dirname(__DIR__) . '/app/Lang/ru/content.php';
        $en = require dirname(__DIR__) . '/app/Lang/en/content.php';

        $this->assertSame('Наверх', $ru['post.back_to_top'] ?? null);
        $this->assertSame('Back to top', $en['post.back_to_top'] ?? null);
    }
}
