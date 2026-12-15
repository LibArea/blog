<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Sanitizer;

use App\Services\EditorJs\Limits;
use App\Services\EditorJs\TextSanitizer;

final class ListRule implements BlockRule
{
    /** Предел пунктов на весь блок (вместе с вложенными). */
    private const MAX_ITEMS = 200;

    /** Предел вложенности — как у ListRenderer. */
    private const MAX_DEPTH = 5;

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

        $total = 0;
        $clean = $this->items($items, 0, $total);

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

    /**
     * @param array<int, mixed> $items
     * @return array<int, mixed>
     */
    private function items(array $items, int $depth, int &$total): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }

        $clean = [];
        foreach ($items as $item) {
            if ($total >= self::MAX_ITEMS) {
                break;
            }

            if (is_array($item)) {
                $content = TextSanitizer::text((string) ($item['content'] ?? ''), Limits::MAX_TEXT);
                $children = is_array($item['items'] ?? null)
                    ? $this->items($item['items'], $depth + 1, $total)
                    : [];
                if ($content === '' && $children === []) {
                    continue;
                }

                $entry = ['content' => $content];
                if ($children !== []) {
                    $entry['items'] = $children;
                }
                $clean[] = $entry;
                $total++;
                continue;
            }

            $text = TextSanitizer::text((string) $item, Limits::MAX_TEXT);
            if ($text !== '') {
                $clean[] = $text;
                $total++;
            }
        }

        return $clean;
    }
}
