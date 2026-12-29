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

        $style = (string) ($data['style'] ?? 'unordered');
        $style = in_array($style, ['ordered', 'unordered', 'checklist'], true) ? $style : 'unordered';

        $total = 0;
        $clean = $this->items($items, 0, $total, $style);

        if ($clean === []) {
            return null;
        }

        $result = ['style' => $style, 'items' => $clean];

        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $start = (int) ($meta['start'] ?? $data['start'] ?? 0);
        if ($start > 0 && $start <= 10000) {
            $result['meta']['start'] = $start;
        }
        $counter = (string) ($meta['counterType'] ?? $data['counterType'] ?? '');
        if (in_array($counter, ['numeric', 'lower-roman', 'upper-roman', 'lower-alpha', 'upper-alpha'], true)) {
            $result['meta']['counterType'] = $counter;
        }

        return $result;
    }

    /**
     * @param array<int, mixed> $items
     * @return array<int, mixed>
     */
    private function items(array $items, int $depth, int &$total, string $style): array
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
                    ? $this->items($item['items'], $depth + 1, $total, $style)
                    : [];
                if ($content === '' && $children === []) {
                    continue;
                }

                $entry = ['content' => $content];
                if ($style === 'checklist') {
                    $entry['meta'] = ['checked' => !empty($item['meta']['checked'] ?? $item['checked'] ?? false)];
                }
                if ($children !== []) {
                    $entry['items'] = $children;
                }
                $clean[] = $entry;
                $total++;
                continue;
            }

            $text = TextSanitizer::text((string) $item, Limits::MAX_TEXT);
            if ($text !== '') {
                $entry = $style === 'checklist'
                    ? ['content' => $text, 'meta' => ['checked' => false]]
                    : $text;
                $clean[] = $entry;
                $total++;
            }
        }

        return $clean;
    }
}
