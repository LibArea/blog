<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Sanitizer;

use App\Services\EditorJs\Limits;
use App\Services\EditorJs\TextSanitizer;

final class ListRule implements BlockRule
{
    public function supports(string $type): bool
    {
        return $type === 'list';
    }

    public function sanitize(string $type, array $data): ?array
    {
        $items = $data['items'] ?? null;
        if (!is_array($items) || $items === []) {
            return null;
        }

        $clean = [];
        foreach (array_slice($items, 0, 200) as $item) {
            if (is_array($item)) {
                $content = TextSanitizer::text((string) ($item['content'] ?? ''), Limits::MAX_TEXT);
                if ($content !== '') {
                    $clean[] = ['content' => $content];
                }
                continue;
            }
            $text = TextSanitizer::text((string) $item, Limits::MAX_TEXT);
            if ($text !== '') {
                $clean[] = $text;
            }
        }

        if ($clean === []) {
            return null;
        }

        return [
            'style' => in_array((string) ($data['style'] ?? ''), ['ordered', 'unordered'], true)
                ? (string) $data['style']
                : 'unordered',
            'items' => $clean,
        ];
    }
}
