<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

use App\Services\EditorJs\InlineHtml;

final class TableRenderer implements BlockRenderer
{
    public function supports(string $type): bool
    {
        return $type === 'table';
    }

    public function render(string $type, array $data, array $tunes): ?string
    {
        if (!is_array($data['content'] ?? null)) {
            return null;
        }

        $html = '<table><tbody>';

        foreach ($data['content'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $html .= '<tr>';
            foreach ($row as $cell) {
                $html .= '<td>' . InlineHtml::rich((string) $cell) . '</td>';
            }
            $html .= '</tr>';
        }

        $html .= '</tbody></table>';

        return $html;
    }
}
