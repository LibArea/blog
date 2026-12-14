<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

use App\Services\EditorJs\InlineHtml;

final class ChecklistRenderer implements BlockRenderer
{
    public function supports(string $type): bool
    {
        return $type === 'checklist';
    }

    public function render(string $type, array $data, array $tunes): ?string
    {
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];

        $html = '<ul class="checklist">';
        $hasItems = false;

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $hasItems = true;
            $checked = !empty($item['checked']) ? ' checked' : '';
            $html .= '<li><label><input type="checkbox" disabled' . $checked . '> '
                . InlineHtml::rich((string) ($item['text'] ?? '')) . '</label></li>';
        }

        $html .= '</ul>';

        return $hasItems ? $html : null;
    }
}
