<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

final class DelimiterRenderer implements BlockRenderer
{
    public function supports(string $type): bool
    {
        return $type === 'delimiter';
    }

    public function render(string $type, array $data, array $tunes): ?string
    {
        return '<hr>';
    }
}
