<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

use App\Services\EditorJs\InlineHtml;

final class HeaderRenderer implements BlockRenderer
{
    public function __construct(private readonly HeadingCounter $counter)
    {
    }

    public function supports(string $type): bool
    {
        return $type === 'header';
    }

    public function render(string $type, array $data, array $tunes): ?string
    {
        $level = (int) ($data['level'] ?? 2);
        $level = in_array($level, [1, 2, 3, 4, 5, 6], true) ? $level : 2;
        $anchor = 'sec-' . $this->counter->next();

        return "<h{$level} id=\"{$anchor}\">" . InlineHtml::rich((string) ($data['text'] ?? '')) . "</h{$level}>";
    }
}
