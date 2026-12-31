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

            $twig = $this->templateSource($path);

            $this->assertTrue(
                str_contains($twig, 'logo_path') || str_contains($twig, 'logo:'),
                "Тема {$theme} не выводит и не передаёт логотип категории"
            );
        }
    }

    /** Содержимое шаблона вместе с подключёнными @shared-секциями. */
    private function templateSource(string $path): string
    {
        $twig = is_file($path) ? (string) file_get_contents($path) : '';
        if (preg_match_all('/@shared\/([A-Za-z0-9_.\/-]+\.twig)/', $twig, $matches) > 0) {
            $sharedRoot = $this->root() . '/themes/_shared/';
            foreach ($matches[1] as $relative) {
                $shared = $sharedRoot . $relative;
                if (is_file($shared)) {
                    $twig .= "\n" . (string) file_get_contents($shared);
                }
            }
        }

        return $twig;
    }
}
