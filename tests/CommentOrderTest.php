<?php

declare(strict_types=1);

use App\Services\Comments\CommentOrder;
use PHPUnit\Framework\TestCase;

final class CommentOrderTest extends TestCase
{
    public function testNormalizeFallsBackToNewest(): void
    {
        $this->assertSame('best', CommentOrder::normalize('best'));
        $this->assertSame('new', CommentOrder::normalize('new'));
        $this->assertSame('new', CommentOrder::normalize('unknown'));
        $this->assertSame('new', CommentOrder::normalize(null));
    }

    public function testNewestSortsByDateDescending(): void
    {
        $rows = [
            ['id' => 1, 'created_at' => '2026-12-16 10:00:00'],
            ['id' => 2, 'created_at' => '2026-12-16 12:00:00'],
            ['id' => 3, 'created_at' => '2026-12-16 11:00:00'],
        ];

        $sorted = CommentOrder::sort($rows, 'new');

        $this->assertSame([2, 3, 1], array_column($sorted, 'id'));
    }

    public function testBestSortsByScoreAndKeepsTree(): void
    {
        $tree = [[
            'id' => 1,
            'created_at' => '2026-12-16 10:00:00',
            'score' => 1,
            'children' => [
                ['id' => 10, 'created_at' => '2026-12-16 10:01:00', 'score' => 0],
                ['id' => 11, 'created_at' => '2026-12-16 10:02:00', 'score' => 3],
            ],
        ], [
            'id' => 2,
            'created_at' => '2026-12-16 09:00:00',
            'score' => 5,
            'children' => [],
        ]];

        $sorted = CommentOrder::sort($tree, 'best');

        $this->assertSame([2, 1], array_column($sorted, 'id'));
        $this->assertSame(1, $sorted[1]['id']);
        $this->assertSame([11, 10], array_column($sorted[1]['children'], 'id'));
    }
}
