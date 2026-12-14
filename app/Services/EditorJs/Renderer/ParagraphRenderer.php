<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

use App\Services\EditorJs\InlineHtml;

final class ParagraphRenderer implements BlockRenderer
{
    public function supports(string $type): bool
    {
        return $type === 'paragraph';
    }

    public function render(string $type, array $data, array $tunes): ?string
    {
        $text = InlineHtml::rich((string) ($data['text'] ?? ''));

        return $text === '' ? null : '<p>' . $text . '</p>';
    }
}
