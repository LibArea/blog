<?php

declare(strict_types=1);

use App\Services\Pagination\PageRows;
use PHPUnit\Framework\TestCase;

/**
 * Строки страницы и COUNT(*) OVER (): счётчик забирается из первой строки,
 * служебная колонка не попадает в выборку.
 */
final class PageRowsTest extends TestCase
{
    public function testSplitsRowsAndTakesTotal(): void
    {
        $rows = [
            ['id' => 3, 'title' => 'Third', 'total' => 42],
            ['id' => 2, 'title' => 'Second', 'total' => 42],
        ];

        [$items, $total] = PageRows::split($rows);

        self::assertSame(42, $total);
        self::assertCount(2, $items);
        self::assertSame(3, $items[0]['id']);
        self::assertArrayNotHasKey('total', $items[0]);
        self::assertArrayNotHasKey('total', $items[1]);
    }

    public function testRowsWithoutTotalGiveZero(): void
    {
        [$items, $total] = PageRows::split([['id' => 1]]);

        self::assertSame(0, $total);
        self::assertSame([['id' => 1]], $items);
    }

    public function testEmptyPage(): void
    {
        self::assertSame([[], 0], PageRows::split([]));
    }

    public function testZeroInFirstRowFallsBackToNextRow(): void
    {
        [$items, $total] = PageRows::split([
            ['id' => 1, 'total' => 0],
            ['id' => 2, 'total' => 7],
        ]);

        self::assertSame(7, $total);
        self::assertCount(2, $items);
    }
}
