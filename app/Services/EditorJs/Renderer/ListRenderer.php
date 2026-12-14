<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

use App\Services\EditorJs\InlineHtml;

final class ListRenderer implements BlockRenderer
{
    private const MAX_DEPTH = 5;

    public function supports(string $type): bool
    {
        return $type === 'list';
    }

    public function render(string $type, array $data, array $tunes): ?string
    {
        $style = ($data['style'] ?? 'unordered') === 'ordered' ? 'ordered' : 'unordered';
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        if ($items === []) {
            return null;
        }

        $tag = $style === 'ordered' ? 'ol' : 'ul';

        return "<{$tag}>" . $this->items($items, $style) . "</{$tag}>";
    }

    /**
     * Пункт нового инструмента EditorJS — объект {content, meta, items},
     * где items — вложенный список.
     *
     * @param array<int, mixed> $items
     */
    private function items(array $items, string $style, int $depth = 0): string
    {
        if ($depth > self::MAX_DEPTH) {
            return '';
        }

        $html = '';
        $tag = $style === 'ordered' ? 'ol' : 'ul';

        foreach ($items as $item) {
            if (is_array($item)) {
                $text = InlineHtml::rich((string) ($item['content'] ?? ''));
                $children = is_array($item['items'] ?? null) ? $item['items'] : [];
            } else {
                $text = InlineHtml::rich((string) $item);
                $children = [];
            }

            $html .= '<li>' . $text;
            if ($children !== []) {
                $html .= "<{$tag}>" . $this->items($children, $style, $depth + 1) . "</{$tag}>";
            }
            $html .= '</li>';
        }

        return $html;
    }
}
