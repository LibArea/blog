<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\EditorJs\EmbedResolver;
use App\Services\EditorJs\Renderer\BlockRenderer;
use App\Services\EditorJs\Renderer\ChecklistRenderer;
use App\Services\EditorJs\Renderer\CodeRenderer;
use App\Services\EditorJs\Renderer\DelimiterRenderer;
use App\Services\EditorJs\Renderer\EmbedRenderer;
use App\Services\EditorJs\Renderer\GalleryRenderer;
use App\Services\EditorJs\Renderer\HeaderRenderer;
use App\Services\EditorJs\Renderer\HeadingCounter;
use App\Services\EditorJs\Renderer\ImageRenderer;
use App\Services\EditorJs\Renderer\LinkRenderer;
use App\Services\EditorJs\Renderer\ListRenderer;
use App\Services\EditorJs\Renderer\ParagraphRenderer;
use App\Services\EditorJs\Renderer\EntryLinkRenderer;
use App\Services\EditorJs\Renderer\QuoteRenderer;
use App\Services\EditorJs\Renderer\TableRenderer;
use App\Services\Hooks\Hooks;
use App\Services\Hooks\HookManager;

/**
 * Рендер контента поста в формате EditorJS (JSON-массив блоков) в безопасный HTML.
 *
 * Текст блоков проходит через белый список inline-разметки (жирный, курсив,
 * ссылки, код и т.п.), всё остальное экранируется — в публичный HTML не попадает
 * произвольный ввод. Неизвестные блоки пропускаются.
 * Ссылки очищаются (разрешены http/https/относительные, mailto).
 *
 * HTML каждого типа блока собирает свой рендерер (App\Services\EditorJs\Renderer).
 */
final class EditorJsRenderer
{
    private readonly HeadingCounter $counter;

    /** @var list<BlockRenderer> */
    private readonly array $renderers;

    /**
     * Хуки нужны только для блоков плагинов: подменяются в тестах,
     * в обычной работе берутся из контейнера при первом незнакомом блоке.
     */
    public function __construct(private readonly ?HookManager $hooks = null)
    {
        $this->counter = new HeadingCounter();
        $this->renderers = [
            new ParagraphRenderer(),
            new HeaderRenderer($this->counter),
            new ListRenderer(),
            new QuoteRenderer(),
            new CodeRenderer(),
            new DelimiterRenderer(),
            new ChecklistRenderer(),
            new ImageRenderer(),
            new GalleryRenderer(),
            new LinkRenderer(),
            new EntryLinkRenderer(),
            new EmbedRenderer(new EmbedResolver($this->hooks ?? new HookManager())),
            new TableRenderer(),
        ];
    }

    /**
     * @param string $json данные из колонки post.content_json
     */
    public function render(string $json): string
    {
        $data = json_decode($json, true);

        if (!is_array($data) || !isset($data['blocks']) || !is_array($data['blocks'])) {
            return '';
        }

        $this->counter->reset();

        $html = [];

        foreach ($data['blocks'] as $block) {
            if (!is_array($block)) {
                continue;
            }

            $type = (string) ($block['type'] ?? '');
            $dataB = $block['data'] ?? [];

            if (!is_array($dataB)) {
                continue;
            }

            $tunes = $block['tunes'] ?? [];

            $out = $this->renderBlock($type, $dataB, is_array($tunes) ? $tunes : []);
            if ($out !== null) {
                $html[] = $out;
            }
        }

        return implode("\n", $html);
    }

    /**
     * Заголовки документа для оглавления. Анкоры совпадают с id в render().
     *
     * @return array<int, array{anchor:string,text:string,level:int}>
     */
    public function headings(string $json): array
    {
        $data = json_decode($json, true);

        if (!is_array($data) || !isset($data['blocks']) || !is_array($data['blocks'])) {
            return [];
        }

        $items = [];
        $index = 0;

        foreach ($data['blocks'] as $block) {
            if (!is_array($block) || (string) ($block['type'] ?? '') !== 'header') {
                continue;
            }

            // Счётчик увеличивается на каждом заголовке — как и при рендере,
            // иначе анкоры разъедутся с id в HTML.
            $index++;

            $d = is_array($block['data'] ?? null) ? $block['data'] : [];
            $level = (int) ($d['level'] ?? 2);
            $level = in_array($level, [1, 2, 3, 4, 5, 6], true) ? $level : 2;

            $text = trim(html_entity_decode(
                strip_tags((string) ($d['text'] ?? '')),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            ));

            if ($text === '') {
                continue;
            }

            $items[] = [
                'anchor' => 'sec-' . $index,
                'text' => $text,
                'level' => $level,
            ];
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $d
     * @param array<string, mixed> $tunes
     */
    private function renderBlock(string $type, array $d, array $tunes = []): ?string
    {
        // Вставка произвольного HTML — не выводим, чтобы не нарушать безопасность.
        if ($type === 'raw') {
            return null;
        }

        foreach ($this->renderers as $renderer) {
            if ($renderer->supports($type)) {
                return $renderer->render($type, $d, $tunes);
            }
        }

        // Блок плагина: он сам решает, как его показать.
        $rendered = $this->hooks()->applyFilters(Hooks::FILTER_EDITOR_BLOCK_RENDER, null, $type, $d);

        return is_string($rendered) && $rendered !== '' ? $rendered : null;
    }

    /**
     * Хуки: переданные явно (тесты) или из контейнера (обычный запрос).
     */
    private function hooks(): HookManager
    {
        return $this->hooks ?? new HookManager();
    }
}
