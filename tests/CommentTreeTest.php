<?php

declare(strict_types=1);

use App\Models\Comment;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

final class CommentTreeTest extends TestCase
{
    private function comment(): Comment
    {
        return new Comment(new MockDatabase());
    }

    public function testOrphanedRepliesBecomeRoots(): void
    {
        $rows = [
            ['id' => 2, 'parent_id' => 1, 'content' => 'ответ'],
            ['id' => 3, 'parent_id' => 1, 'content' => 'ещё ответ'],
        ];

        $tree = $this->comment()->tree($rows);

        $this->assertCount(2, $tree);
        $this->assertSame('ответ', $tree[0]['content']);
        $this->assertSame([], $tree[0]['children']);
    }

    public function testNestedReplyKeepsParent(): void
    {
        $rows = [
            ['id' => 1, 'parent_id' => null, 'content' => 'корень'],
            ['id' => 2, 'parent_id' => 1, 'content' => 'ответ'],
        ];

        $tree = $this->comment()->tree($rows);

        $this->assertCount(1, $tree);
        $this->assertCount(1, $tree[0]['children']);
        $this->assertSame('ответ', $tree[0]['children'][0]['content']);
    }

    public function testRootIdsMapEachReplyToThreadRoot(): void
    {
        $rows = [
            ['id' => 1, 'parent_id' => null],
            ['id' => 2, 'parent_id' => 1],
            ['id' => 3, 'parent_id' => 2],
            ['id' => 4, 'parent_id' => null],
        ];

        $this->assertSame([1 => 1, 2 => 1, 3 => 1, 4 => 4], $this->comment()->rootIdsFor($rows));
    }
}
