<?php

declare(strict_types=1);

use App\Services\Pagination\Paginator;
use PHPUnit\Framework\TestCase;

/**
 * Пагинатор: последняя страница, кламп страницы за пределами списка,
 * ограничение limit и повторный запрос ровно один раз.
 */
final class PaginatorTest extends TestCase
{
    public function testLastPageNeverBelowOne(): void
    {
        $this->assertSame(1, Paginator::lastPageFor(0, 10));
        $this->assertSame(1, Paginator::lastPageFor(10, 10));
        $this->assertSame(2, Paginator::lastPageFor(11, 10));
        $this->assertSame(4, Paginator::lastPageFor(100, 30));
    }

    public function testForTotalClampsRequestedPage(): void
    {
        $pager = Paginator::forTotal(9, 10, 25);

        $this->assertSame(3, $pager->page());
        $this->assertSame(3, $pager->lastPage());
        $this->assertSame(25, $pager->total());
        $this->assertSame(20, $pager->offset());
        $this->assertSame(['page' => 3, 'last_page' => 3, 'total' => 25], $pager->toArray());
    }

    public function testClampLimitBringsWildValuesBack(): void
    {
        $this->assertSame(20, Paginator::clampLimit(0));
        $this->assertSame(20, Paginator::clampLimit(-5));
        $this->assertSame(100, Paginator::clampLimit(5000));
        $this->assertSame(15, Paginator::clampLimit(15));
        $this->assertSame(30, Paginator::clampLimit(0, 30));
        $this->assertSame(50, Paginator::clampLimit(0, 500, 50), 'default не может превышать max');
        $this->assertSame(1, Paginator::clampLimit(0, 0, 0));
    }

    public function testLoadClampsPageAndRefetchesOnce(): void
    {
        $calls = [];
        $fetch = static function (int $limit, int $offset) use (&$calls): array {
            $calls[] = [$limit, $offset];

            // 25 записей: [21..25] на третьей странице, [11..20] на второй.
            return [[['id' => $offset + 1]], 25];
        };

        [$pager, $rows] = Paginator::load(5, 10, $fetch);

        $this->assertSame([[10, 40], [10, 20]], $calls, 'сначала запрошенная страница, затем последняя');
        $this->assertSame(3, $pager->page());
        $this->assertSame(3, $pager->lastPage());
        $this->assertSame([['id' => 21]], $rows);
    }

    public function testLoadDoesNotRefetchWhenPageIsValid(): void
    {
        $calls = 0;
        $fetch = static function (int $limit, int $offset) use (&$calls): array {
            $calls++;

            return [[['id' => 1]], 25];
        };

        [$pager] = Paginator::load(2, 10, $fetch);

        $this->assertSame(1, $calls);
        $this->assertSame(2, $pager->page());
        $this->assertSame(10, $pager->offset());
    }

    public function testLoadOnEmptyListGivesFirstPage(): void
    {
        [$pager, $rows] = Paginator::load(7, 10, static fn (int $limit, int $offset): array => [[], 0]);

        $this->assertSame(1, $pager->page());
        $this->assertSame(1, $pager->lastPage());
        $this->assertSame([], $rows);
    }
}
