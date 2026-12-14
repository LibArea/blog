<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

use App\Services\EditorJs\InlineHtml;

final class QuoteRenderer implements BlockRenderer
{
    public function supports(string $type): bool
    {
        return $type === 'quote';
    }

    public function render(string $type, array $data, array $tunes): ?string
    {
        $text = InlineHtml::rich((string) ($data['text'] ?? ''));
        if ($text === '') {
            return null;
        }

        $caption = InlineHtml::rich((string) ($data['caption'] ?? ''));

        return '<blockquote>' . $text . ($caption !== '' ? '<cite>' . $caption . '</cite>' : '') . '</blockquote>';
    }
}
