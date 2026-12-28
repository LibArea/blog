<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Шапка страницы с логотипом категории — общий компонент:
 * .head[data-with-logo] выравнивает логотип и текст слева, а не через space-between.
 */
final class CategoryHeadCssTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__);
    }

    public function testSharedHeadWithLogoAlignsLeft(): void
    {
        $css = (string) file_get_contents($this->root() . '/public/assets/css/public-base.css');

        $this->assertStringContainsString('.head[data-with-logo] {', $css);
        $this->assertMatchesRegularExpression(
            '/\.head\[data-with-logo\]\s*\{[^}]*justify-content:\s*flex-start;/s',
            $css
        );
    }

    public function testEveryThemeRendersCategoryLogo(): void
    {
        foreach (['default', 'habra', 'journal', 'medium', 'minimal', 'notebook'] as $theme) {
            $path = $this->root() . '/themes/' . $theme . '/blog/category.twig';
            $this->assertFileExists($path);

            $twig = (string) file_get_contents($path);

            $this->assertTrue(
                str_contains($twig, 'logo_path') || str_contains($twig, 'logo:'),
                "Тема {$theme} не выводит и не передаёт логотип категории"
            );
        }
    }
}
