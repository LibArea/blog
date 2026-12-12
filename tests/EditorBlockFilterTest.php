<?php

declare(strict_types=1);

use App\Services\EditorJsRenderer;
use App\Services\Hooks\HookManager;
use PHPUnit\Framework\TestCase;

/**
 * Блоки плагинов: свой тип рендерится через фильтр editor.block.render,
 * неизвестный без обработчика по-прежнему пропускается.
 */
final class EditorBlockFilterTest extends TestCase
{
    private function content(string $type, array $data): string
    {
        return (string) json_encode([
            'blocks' => [[
                'type' => $type,
                'data' => $data,
            ]],
        ], JSON_UNESCAPED_UNICODE);
    }

    public function testPluginBlockIsRenderedByFilter(): void
    {
        $hooks = new HookManager();
        $hooks->addFilter('editor.block.render', static function ($html, string $type, array $data): ?string {
            if ($type !== 'portfolio') {
                return $html;
            }

            return '<div class="portfolio" data-id="' . (int) ($data['album'] ?? 0) . '"></div>';
        });

        $renderer = new EditorJsRenderer($hooks);
        $html = $renderer->render($this->content('portfolio', ['album' => 7]));

        $this->assertSame('<div class="portfolio" data-id="7"></div>', $html);
    }

    public function testUnknownBlockWithoutFilterIsSkipped(): void
    {
        $renderer = new EditorJsRenderer(new HookManager());

        $this->assertSame('', $renderer->render($this->content('mystery', ['x' => 1])));
    }

    public function testFilterCannotBreakBuiltInBlocks(): void
    {
        $hooks = new HookManager();
        $hooks->addFilter('editor.block.render', static fn ($html, string $type): ?string => 'подмена ' . $type);

        $renderer = new EditorJsRenderer($hooks);

        // Встроенный абзац собирается ядром, фильтр к нему не применяется.
        $this->assertSame('<p>Текст</p>', $renderer->render($this->content('paragraph', ['text' => 'Текст'])));
    }

    public function testEmptyFilterResultSkipsBlock(): void
    {
        $hooks = new HookManager();
        $hooks->addFilter('editor.block.render', static fn (): ?string => null);

        $renderer = new EditorJsRenderer($hooks);

        $this->assertSame('', $renderer->render($this->content('portfolio', ['album' => 1])));
    }
}
