<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

use App\Services\EditorJs\InlineHtml;

final class CodeRenderer implements BlockRenderer
{
    public function supports(string $type): bool
    {
        return $type === 'code';
    }

    public function render(string $type, array $data, array $tunes): ?string
    {
        return '<pre><code>' . InlineHtml::escape((string) ($data['code'] ?? $data['text'] ?? '')) . '</code></pre>';
    }
}
