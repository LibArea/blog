<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Подпись изображения в EditorJS: внеслойное правило не должно проигрывать
 * глобальному `.cdx-input[data-placeholder]:before` из ядра EditorJS.
 */
final class ImageCaptionCssTest extends TestCase
{
    public function testCaptionPlaceholderRulesOverrideEditorCoreUnlayered(): void
    {
        $path = dirname(__DIR__) . '/public/assets/css/editor-tools.css';
        $css = (string) file_get_contents($path);

        $selector = '.cdx-block.image-tool .image-tool__caption[contenteditable][data-placeholder]::before';
        $rulePos = strpos($css, $selector);
        $this->assertNotFalse($rulePos, 'Нет внеслойного правила для placeholder подписи');

        $layerStart = strpos($css, '@layer vendor {');
        $this->assertNotFalse($layerStart, 'Не найден @layer vendor в editor-tools.css');

        $depth = 0;
        $layerEnd = null;
        $length = strlen($css);
        for ($i = $layerStart; $i < $length; $i++) {
            if ($css[$i] === '{') {
                $depth++;
            } elseif ($css[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    $layerEnd = $i;
                    break;
                }
            }
        }

        $this->assertNotNull($layerEnd, 'Не найден конец @layer vendor');
        $this->assertGreaterThan($layerEnd, $rulePos, 'Правило подписи должно быть вне @layer vendor');

        $this->assertMatchesRegularExpression(
            '/\.cdx-block\.image-tool \.image-tool__caption\[contenteditable\]\[data-placeholder\]::before\s*\{[^}]*display:\s*none;[^}]*content:\s*none;[^}]*position:\s*absolute\s*!important;/s',
            $css
        );
        $this->assertMatchesRegularExpression(
            '/\.cdx-block\.image-tool \.image-tool__caption\[contenteditable\]\[data-placeholder\]:empty::before\s*\{[^}]*display:\s*block;[^}]*content:\s*attr\(data-placeholder\);/s',
            $css
        );
        $this->assertStringContainsString(
            '.cdx-block.image-tool .image-tool__caption[contenteditable][data-placeholder]:empty:focus::before',
            $css
        );
    }
}
