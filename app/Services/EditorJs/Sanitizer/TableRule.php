<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Sanitizer;

use App\Services\EditorJs\TextSanitizer;

final class TableRule implements BlockRule
{
    public function supports(string $type): bool
    {
        return $type === 'table';
    }

    public function sanitize(string $type, array $data): ?array
    {
        $content = $data['content'] ?? null;
        if (!is_array($content) || $content === []) {
            return null;
        }

        $rows = [];
        foreach (array_slice($content, 0, 100) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = array_map(
                static fn ($cell) => TextSanitizer::text((string) $cell, 1000),
                array_slice(array_values($row), 0, 20)
            );
        }

        return $rows === [] ? null : ['content' => $rows, 'withHeadings' => !empty($data['withHeadings'])];
    }
}
