<?php

declare(strict_types=1);

use App\Models\Db;
use App\Models\EntryAdminQuery;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

/**
 * Списки админки учитывают разделы, где пользователь — модератор.
 */
final class EntryAdminQuerySectionTest extends TestCase
{
    protected function tearDown(): void
    {
        Db::setAdapter(null);
    }

    public function testAdminPageFiltersByModeratedSections(): void
    {
        $mock = new MockDatabase();
        Db::setAdapter($mock);

        [$posts, $total] = (new EntryAdminQuery(Db::adapter()))->adminPage('review', '', 'pending', 20, 0, 55, [7, 9]);

        $this->assertSame([], $posts);
        $this->assertSame(0, $total);

        $queries = $mock->queries();
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('term_relationships', $queries[0][0]);
        $this->assertStringContainsString("t.`taxonomy` = 'category'", $queries[0][0]);
        $this->assertStringContainsString('t.`id` IN (?,?)', $queries[0][0]);
        $this->assertSame(['review', 55, 55, 7, 9, 'pending', 20, 0], $queries[0][1]);
    }

    public function testAdminPageWithoutSectionsKeepsAuthorOnlyFilter(): void
    {
        $mock = new MockDatabase();
        Db::setAdapter($mock);

        (new EntryAdminQuery(Db::adapter()))->adminPage('review', '', 'all', 20, 0, 55);

        $sql = $mock->queries()[0][0];
        $this->assertStringNotContainsString('term_relationships', $sql);
        $this->assertStringContainsString('p.`author_id` = ?', $sql);
    }

    public function testAdminCountsUsesSectionFilter(): void
    {
        $mock = new MockDatabase();
        Db::setAdapter($mock);

        $counts = (new EntryAdminQuery(Db::adapter()))->adminCounts('review', 55, [7]);

        $queries = $mock->queries();
        $this->assertStringContainsString('term_relationships', $queries[0][0]);
        $this->assertSame(['review', 55, 55, 7], $queries[0][1]);
        $this->assertSame(0, $counts['pending']);
        $this->assertSame(0, $counts['deleted']);
    }

    public function testTrashedPageUsesSectionFilter(): void
    {
        $mock = new MockDatabase();
        Db::setAdapter($mock);

        (new EntryAdminQuery(Db::adapter()))->trashedPage(20, 0, 55, 'review', [7]);

        $sql = $mock->queries()[0][0];
        $this->assertStringContainsString('deleted_at` IS NOT NULL', $sql);
        $this->assertStringContainsString('term_relationships', $sql);
    }
}
