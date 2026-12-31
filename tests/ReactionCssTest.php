<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Кнопки реакций — общий компонент: базовые стили живут в public-base.css
 * в слое base, темы не дублируют базовый блок и не рисуют рамку.
 */
final class ReactionCssTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__);
    }

    public function testBaseReactionRulesLiveInPublicBase(): void
    {
        $css = (string) file_get_contents($this->root() . '/public/assets/css/public-base.css');

        $this->assertStringContainsString('@layer base', $css);
        $this->assertStringContainsString('.m-reactions { display: flex; flex-wrap: wrap; gap: 10px; margin: 14px 0 0; }', $css);
        $this->assertStringContainsString('.m-reaction {', $css);
        $this->assertStringContainsString('.m-comment .m-reaction {', $css);
    }

    public function testThemesDoNotDuplicateBaseReactionBlock(): void
    {
        foreach (['default', 'medium', 'habra'] as $theme) {
            $file = $this->root() . '/themes/' . $theme . '/assets/theme.css';
            if (!is_file($file)) {
                $file = $this->root() . '/themes/default/assets/theme.css';
            }
            $css = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression(
                '/^\.m-reaction\s*\{/m',
                $css,
                "Тема {$theme} дублирует базовый блок .m-reaction"
            );
            $this->assertDoesNotMatchRegularExpression(
                '/^\.m-reactions\s*\{/m',
                $css,
                "Тема {$theme} дублирует базовый блок .m-reactions"
            );
        }
    }

    public function testReactionRulesHaveNoBorder(): void
    {
        $files = [
            $this->root() . '/public/assets/css/public-base.css',
            $this->root() . '/themes/notebook/assets/notebook.css',
        ];

        foreach ($files as $file) {
            $css = (string) file_get_contents($file);
            preg_match_all('/[^{}]*\.m-reaction[^{}]*\{[^{}]*\}/i', $css, $matches);

            foreach ($matches[0] as $block) {
                preg_match_all('/\b(border(?:-color)?)\s*:\s*([^;]+);/i', $block, $decls, PREG_SET_ORDER);

                foreach ($decls as $decl) {
                    $property = strtolower($decl[1]);
                    $value = strtolower(trim($decl[2]));

                    if ($property === 'border-color') {
                        $this->fail("border-color у реакции в {$file}: {$block}");
                    }

                    if ($property === 'border') {
                        $this->assertContains($value, ['0', '0px', 'none'], "рамка у реакции в {$file}: {$block}");
                    }
                }
            }
        }
    }
}
