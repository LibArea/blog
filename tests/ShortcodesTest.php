<?php

declare(strict_types=1);

use App\Services\Content\Shortcodes;
use App\Services\Hooks\HookManager;
use PHPUnit\Framework\TestCase;

/**
 * Шорткоды: раскрываются только зарегистрированные имена, аргументы
 * разбираются в массив, неизвестные скобки остаются в тексте.
 */
final class ShortcodesTest extends TestCase
{
    private function hooks(): HookManager
    {
        return new HookManager();
    }

    public function testRegisteredShortcodeIsExpanded(): void
    {
        $hooks = $this->hooks();
        $hooks->addFilter('shortcode.ad', static fn ($value, array $attrs): string => '<div class="ad">' . ($attrs['slot'] ?? '') . '</div>');

        $html = (new Shortcodes($hooks))->expand('<p>[ad slot=top]</p>');

        $this->assertSame('<p><div class="ad">top</div></p>', $html);
    }

    public function testUnknownShortcodeStaysVisible(): void
    {
        $hooks = $this->hooks();
        $hooks->addFilter('shortcode.ad', static fn (): string => 'реклама');

        $html = (new Shortcodes($hooks))->expand('<code>arr[0]</code> и [unknown]');

        $this->assertSame('<code>arr[0]</code> и [unknown]', $html);
    }

    public function testQuotedAttributesKeepSpaces(): void
    {
        $hooks = $this->hooks();
        $hooks->addFilter('shortcode.box', static fn ($value, array $attrs): string => $attrs['title'] . '|' . $attrs['size']);

        $html = (new Shortcodes($hooks))->expand('[box title="Два слова" size=2]');

        $this->assertSame('Два слова|2', $html);
    }

    public function testNullResultLeavesShortcode(): void
    {
        $hooks = $this->hooks();
        $hooks->addFilter('shortcode.raw', static fn (): ?string => null);

        $html = (new Shortcodes($hooks))->expand('[raw]');

        $this->assertSame('[raw]', $html);
    }

    public function testContextIsPassedToHandler(): void
    {
        $hooks = $this->hooks();
        $hooks->addFilter('shortcode.post_id', static fn ($value, array $attrs, array $context): string => (string) ($context['id'] ?? 0));

        $html = (new Shortcodes($hooks))->expand('[post_id]', ['id' => 42]);

        $this->assertSame('42', $html);
    }

    public function testLimitStopsExpansion(): void
    {
        $hooks = $this->hooks();
        $hooks->addFilter('shortcode.x', static fn (): string => 'X');

        $html = (new Shortcodes($hooks))->expand(str_repeat('[x]', Shortcodes::LIMIT + 5));

        $this->assertSame(str_repeat('X', Shortcodes::LIMIT) . str_repeat('[x]', 5), $html);
    }

    public function testNoBracketsMeansNoWork(): void
    {
        $hooks = $this->hooks();

        $this->assertSame('<p>текст</p>', (new Shortcodes($hooks))->expand('<p>текст</p>'));
    }
}
