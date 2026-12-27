<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Настройки изображения из редактора («Растянуть», «С рамкой», «С фоном»)
 * должны работать в любой теме: правила общие и не привязаны к обёртке контента темы.
 */
final class ImageBlockCssTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__);
    }

    public function testUniversalRulesLiveInPublicBase(): void
    {
        $css = (string) file_get_contents($this->root() . '/public/assets/css/public-base.css');

        foreach (['.image-block.image-stretched', '.image-block.image-bordered', '.image-block.image-background'] as $selector) {
            $this->assertStringContainsString($selector, $css, "Нет общего правила {$selector}");
        }

        $this->assertStringContainsString('width: min(960px, calc(100vw - 32px));', $css);
        $this->assertStringContainsString('margin-left: calc((100% - min(960px, 100vw - 32px)) / 2);', $css);
    }

    public function testThemesDoNotScopeImageRulesToTheirWrapper(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root() . '/themes', FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'css') {
                continue;
            }

            $css = (string) file_get_contents($file->getPathname());
            foreach (['image-stretched', 'image-bordered', 'image-background'] as $needle) {
                $this->assertStringNotContainsString(
                    $needle,
                    $css,
                    'Правило для изображения не должно дублироваться в теме: ' . $file->getPathname()
                );
            }
        }
    }
}
