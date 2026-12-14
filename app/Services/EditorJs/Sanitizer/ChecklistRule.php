<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Sanitizer;

use App\Services\EditorJs\Limits;
use App\Services\EditorJs\TextSanitizer;

final class ChecklistRule implements BlockRule
{
    public function supports(string $type): bool
    {
        return $type === 'checklist';
    }

    public function sanitize(string $type, array $data): ?array
    {
        $items = $data['items'] ?? null;
        if (!is_array($items) || $items === []) {
            return null;
        }

        $clean = [];
        foreach (array_slice($items, 0, 200) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $text = TextSanitizer::text((string) ($item['text'] ?? ''), Limits::MAX_TEXT);
            if ($text === '') {
                continue;
            }
            $clean[] = ['text' => $text, 'checked' => !empty($item['checked'])];
        }

        return $clean === [] ? null : ['items' => $clean];
    }
}
