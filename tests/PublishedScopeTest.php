<?php

declare(strict_types=1);

use App\Models\Db;
use App\Models\PublishedScope;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/MockDatabase.php';

final class PublishedScopeTest extends TestCase
{
    protected function setUp(): void
    {
        Db::setAdapter(new MockDatabase());
    }

    protected function tearDown(): void
    {
        Db::setAdapter(null);
    }

    public function testBuildsConditionWithQuotedTypeAndAlias(): void
    {
        $sql = PublishedScope::where('p', 'post');

        $this->assertStringContainsString("p.`type` = 'post'", $sql);
        $this->assertStringContainsString("p.`status` = 'published'", $sql);
        $this->assertStringContainsString('p.`deleted_at` IS NULL', $sql);
    }

    public function testAllowsEmptyAlias(): void
    {
        $sql = PublishedScope::where('', 'page');

        $this->assertStringStartsWith("`type` = 'page'", $sql);
    }

    public function testRejectsInvalidAlias(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PublishedScope::where('p; DROP TABLE users', 'post');
    }

    public function testRejectsInvalidType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PublishedScope::where('p', "post' OR 1=1");
    }
}
