<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

use App\Services\EditorJs\InlineHtml;

final class LinkRenderer implements BlockRenderer
{
    public function supports(string $type): bool
    {
        return $type === 'linkTool' || $type === 'link';
    }

    public function render(string $type, array $data, array $tunes): ?string
    {
        $url = InlineHtml::cleanUrl((string) ($data['link'] ?? $data['url'] ?? ''));
        if ($url === '') {
            return null;
        }

        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $title = InlineHtml::escape((string) ($data['name'] ?? $meta['title'] ?? $url));

        return '<p class="link-tool"><a href="' . InlineHtml::escape($url) . '" target="_blank" rel="noopener noreferrer">'
            . $title . '</a></p>';
    }
}
