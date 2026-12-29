<?php

declare(strict_types=1);

use App\Models\Media;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

final class MediaOwnerFilterTest extends TestCase
{
    public function testAllWithOwnerFiltersByUserId(): void
    {
        $db = new MockDatabase();
        $media = new Media($db);

        $media->all(10, 5, 42);

        $queries = $db->queries();
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('WHERE `user_id` = ?', $queries[0][0]);
        $this->assertSame([42, 10, 5], $queries[0][1]);
    }

    public function testAllWithoutOwnerReturnsFullLibrary(): void
    {
        $db = new MockDatabase();
        $media = new Media($db);

        $media->all(10);

        $queries = $db->queries();
        $this->assertStringNotContainsString('WHERE `user_id`', $queries[0][0]);
        $this->assertSame([10, 0], $queries[0][1]);
    }

    public function testSearchWithOwnerCombinesOwnerAndQueryFilters(): void
    {
        $db = new MockDatabase();
        $media = new Media($db);

        $media->search('cat', 24, 0, 42);

        $queries = $db->queries();
        $this->assertStringContainsString('`user_id` = ? AND (`path` LIKE ?', $queries[0][0]);
        $this->assertSame([42, '%cat%', '%cat%', 24, 0], $queries[0][1]);
    }

    public function testCountWithOwnerFiltersByUserId(): void
    {
        $db = new MockDatabase();
        $media = new Media($db);

        $media->count(42);

        $queries = $db->queries();
        $this->assertStringContainsString('WHERE `user_id` = ?', $queries[0][0]);
        $this->assertSame([42], $queries[0][1]);
    }
}
