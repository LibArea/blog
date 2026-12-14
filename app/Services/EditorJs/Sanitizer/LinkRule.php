<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Sanitizer;

use App\Services\EditorJs\TextSanitizer;

final class LinkRule implements BlockRule
{
    public function supports(string $type): bool
    {
        return $type === 'linkTool' || $type === 'link';
    }

    public function sanitize(string $type, array $data): ?array
    {
        $link = TextSanitizer::url((string) ($data['link'] ?? ''));
        if ($link === '') {
            return null;
        }

        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];

        return [
            'link' => $link,
            'meta' => [
                'title' => TextSanitizer::text((string) ($meta['title'] ?? ''), 300),
                'description' => TextSanitizer::text((string) ($meta['description'] ?? ''), 500),
                'image' => ['url' => TextSanitizer::url((string) ($meta['image']['url'] ?? ''))],
            ],
        ];
    }
}
