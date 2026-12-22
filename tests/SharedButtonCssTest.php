<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Общие кнопки публичной части: модификаторы не должны проигрывать базе по специфичности.
 */
final class SharedButtonCssTest extends TestCase
{
    public function testButtonModifiersWinOverBaseRule(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__) . '/public/assets/css/public-base.css');

        $this->assertStringContainsString('.btn:where(:not(.btn-primary)', $css);
        $this->assertStringNotContainsString('.btn:not(.btn-primary)', $css);

        foreach (['.btn--primary', '.btn--danger', '.btn--small', '.btn--wide', '.btn--pill'] as $modifier) {
            $this->assertStringContainsString($modifier, $css);
        }
    }
}
