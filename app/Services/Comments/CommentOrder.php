<?php

declare(strict_types=1);

namespace App\Services\Comments;

/**
 * Порядок комментариев: новые сверху или лучшие по сумме реакций.
 *
 * Работает и с плоским списком, и с деревом (сортирует каждый уровень
 * siblings отдельно, сохраняя вложенность).
 */
final class CommentOrder
{
    public const NEWEST = 'new';

    public const BEST = 'best';

    public static function normalize(mixed $value): string
    {
        return trim((string) $value) === self::BEST ? self::BEST : self::NEWEST;
    }

    /**
     * @param array<int, array<string, mixed>> $comments
     * @return array<int, array<string, mixed>>
     */
    public static function sort(array $comments, string $sort): array
    {
        $mode = self::normalize($sort);

        usort($comments, static fn (array $a, array $b): int => self::compare($a, $b, $mode));

        foreach ($comments as &$comment) {
            if (!empty($comment['children']) && is_array($comment['children'])) {
                $comment['children'] = self::sort($comment['children'], $mode);
            }
        }
        unset($comment);

        return $comments;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function compare(array $a, array $b, string $mode): int
    {
        if ($mode === self::BEST) {
            $score = (int) ($b['score'] ?? 0) <=> (int) ($a['score'] ?? 0);
            if ($score !== 0) {
                return $score;
            }
        }

        return [(string) ($b['created_at'] ?? ''), (int) ($b['id'] ?? 0)]
            <=> [(string) ($a['created_at'] ?? ''), (int) ($a['id'] ?? 0)];
    }
}
