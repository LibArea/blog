<?php

declare(strict_types=1);

use App\Models\Db;
use App\Models\UserQuery;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

/**
 * Выборка пользователей для поля «Соавторы»: первые 500 и выбранные вне лимита,
 * плюс поиск подсказок.
 */
final class UserQueryCoauthorTest extends TestCase
{
    protected function tearDown(): void
    {
        Db::setAdapter(null);
    }

    public function testPickerAddsSelectedUsersOutsideLimit(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            ['id' => 1, 'username' => 'alice', 'role' => 'editor'],
        ]);
        $mock->rowsForNext([
            ['id' => 9, 'username' => 'zoe', 'role' => 'user'],
        ]);
        Db::setAdapter($mock);

        $users = (new UserQuery(Db::adapter()))->forCoauthorPicker([9, 1, 9]);

        $this->assertSame([
            ['id' => 1, 'username' => 'alice', 'role' => 'editor'],
            ['id' => 9, 'username' => 'zoe', 'role' => 'user'],
        ], $users);

        $queries = $mock->queries();
        $this->assertCount(2, $queries);
        $this->assertStringContainsString('`deleted_at` IS NULL', $queries[0][0]);
        $this->assertSame([500], $queries[0][1]);
        $this->assertStringContainsString('`id` IN (?)', $queries[1][0]);
        $this->assertSame([9], $queries[1][1]);
    }

    public function testPickerSkipsExtraQueryWhenSelectedUsersAreInFirstPage(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            ['id' => 1, 'username' => 'alice', 'role' => 'editor'],
        ]);
        Db::setAdapter($mock);

        $users = (new UserQuery(Db::adapter()))->forCoauthorPicker([1]);

        $this->assertCount(1, $users);
        $this->assertCount(1, $mock->queries());
    }

    public function testSuggestReturnsEmptyForBlankQuery(): void
    {
        $mock = new MockDatabase();
        Db::setAdapter($mock);

        $this->assertSame([], (new UserQuery(Db::adapter()))->suggestCoauthors('   '));
        $this->assertSame([], $mock->queries());
    }

    public function testSuggestEscapesLikeAndSearchesUsernameAndEmail(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            ['id' => 7, 'username' => 'bob_100%', 'role' => 'user'],
        ]);
        Db::setAdapter($mock);

        $items = (new UserQuery(Db::adapter()))->suggestCoauthors(' 100%_ ', 15);

        $this->assertSame([
            ['id' => 7, 'username' => 'bob_100%', 'role' => 'user'],
        ], $items);

        $queries = $mock->queries();
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('`username` LIKE ?', $queries[0][0]);
        $this->assertStringContainsString('`email` LIKE ?', $queries[0][0]);
        $this->assertSame(['%100\%\_%', '%100\%\_%', 15], $queries[0][1]);
    }
}
