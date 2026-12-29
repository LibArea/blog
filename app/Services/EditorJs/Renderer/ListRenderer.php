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
        $style = (string) ($data['style'] ?? 'unordered');
        $style = in_array($style, ['ordered', 'unordered', 'checklist'], true) ? $style : 'unordered';
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        if ($items === []) {
            return null;
        }

        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $attrs = '';
        $tag = $style === 'ordered' ? 'ol' : 'ul';
        if ($style === 'ordered') {
            $start = (int) ($meta['start'] ?? 0);
            if ($start > 0) {
                $attrs .= ' start="' . $start . '"';
            }
            $counter = (string) ($meta['counterType'] ?? '');
            $listStyle = match ($counter) {
                'lower-roman' => 'lower-roman',
                'upper-roman' => 'upper-roman',
                'lower-alpha' => 'lower-alpha',
                'upper-alpha' => 'upper-alpha',
                default => '',
            };
            if ($listStyle !== '') {
                $attrs .= ' style="list-style-type:' . $listStyle . '"';
            }
        } elseif ($style === 'checklist') {
            $attrs .= ' class="checklist"';
        }

        return "<{$tag}{$attrs}>" . $this->items($items, $style) . "</{$tag}>";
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
        $nestedAttrs = $style === 'checklist' ? ' class="checklist"' : '';

        foreach ($items as $item) {
            $checked = '';
            if (is_array($item)) {
                $text = InlineHtml::rich((string) ($item['content'] ?? ''));
                $children = is_array($item['items'] ?? null) ? $item['items'] : [];
                $meta = is_array($item['meta'] ?? null) ? $item['meta'] : [];
                if ($style === 'checklist') {
                    $checked = !empty($meta['checked']) ? ' checked' : '';
                }
            } else {
                $text = InlineHtml::rich((string) $item);
                $children = [];
            }

            if ($style === 'checklist') {
                $html .= '<li><label><input type="checkbox" disabled' . $checked . '> ' . $text . '</label>';
            } else {
                $html .= '<li>' . $text;
            }
            if ($children !== []) {
                $html .= "<{$tag}{$nestedAttrs}>" . $this->items($children, $style, $depth + 1) . "</{$tag}>";
            }
            $html .= '</li>';
        }

        return $html;
    }
}
