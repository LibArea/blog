<?php

declare(strict_types=1);

use App\Models\Db;
use App\Models\Reaction;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

/**
 * Юнит-тест модели Reaction через in-memory MockDatabase.
 *
 * Модели — классы статических методов, которые ходят через фасад App\Models\Db.
 * Здесь фасад переключается на MockDatabase, поэтому транзакция, FOR UPDATE и
 * ветки добавить/снять/изменить тестируются БЕЗ Hleb2 и MySQL.
 */
final class ReactionModelTest extends TestCase
{
    protected function setUp(): void
    {
        Db::setAdapter(new MockDatabase());
    }

    protected function tearDown(): void
    {
        Db::setAdapter(null);
    }

    public function testToggleAddsWhenNoExistingReaction(): void
    {
        $mock = new MockDatabase();
        // 1) SELECT цели для FOR UPDATE (posts)  → есть строка цели
        $mock->rowsForPrefix('SELECT `id` FROM `entries`', [['id' => 5]]);
        // 2) SELECT существующей реакции → нет
        $mock->rowsForPrefix('SELECT `id`, `kind` FROM `reactions`', []);
        // 3) COUNT(group by kind) → одна запись kind=like
        $mock->rowsForPrefix('SELECT `kind`, COUNT(*)', [['kind' => 'like', 'cnt' => '1']]);
        Db::setAdapter($mock);

        $result = (new Reaction(Db::adapter()))->toggle('post', 5, 'actor-1', 3, 'like');

        $this->assertSame('added', $result['action']);
        $this->assertTrue($result['active']);
        $this->assertSame('like', $result['kind']);
        $this->assertNull($result['previous_kind']);
        // Счётчик like = 1
        $this->assertSame(1, $result['counts']['like']);
        // Был выполнен INSERT в reactions
        $this->assertTrue(
            $mock->executedPrefix('INSERT INTO `reactions`'),
            'Добавление должно выполнить INSERT в таблицу реакций'
        );
    }

    public function testToggleRemovesWhenSameKind(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForPrefix('SELECT `id` FROM `entries`', [['id' => 5]]);
        // Существующая реакция того же вида → снятие
        $mock->rowsForPrefix('SELECT `id`, `kind` FROM `reactions`', [['id' => 1, 'kind' => 'like']]);
        $mock->rowsForPrefix('SELECT `kind`, COUNT(*)', []);
        Db::setAdapter($mock);

        $result = (new Reaction(Db::adapter()))->toggle('post', 5, 'actor-1', 3, 'like');

        $this->assertSame('removed', $result['action']);
        $this->assertFalse($result['active']);
        $this->assertSame('like', $result['previous_kind']);
        $this->assertTrue($mock->executedPrefix('DELETE FROM `reactions`'));
    }

    public function testToggleChangesWhenDifferentKind(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForPrefix('SELECT `id` FROM `entries`', [['id' => 5]]);
        // Существующая like, ставим heart → изменение
        $mock->rowsForPrefix('SELECT `id`, `kind` FROM `reactions`', [['id' => 1, 'kind' => 'like']]);
        $mock->rowsForPrefix('SELECT `kind`, COUNT(*)', [['kind' => 'heart', 'cnt' => '1']]);
        Db::setAdapter($mock);

        $result = (new Reaction(Db::adapter()))->toggle('post', 5, 'actor-1', 3, 'heart');

        $this->assertSame('changed', $result['action']);
        $this->assertTrue($result['active']);
        $this->assertSame('like', $result['previous_kind']);
        $this->assertTrue($mock->executedPrefix('UPDATE `reactions`'));
    }

    public function testCommentTargetLocksCommentRow(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForPrefix('SELECT `id` FROM `comments`', [['id' => 9]]);
        $mock->rowsForPrefix('SELECT `id`, `kind` FROM `reactions`', []);
        $mock->rowsForPrefix('SELECT `kind`, COUNT(*)', []);
        Db::setAdapter($mock);

        (new Reaction(Db::adapter()))->toggle('comment', 9, 'actor-9', null, 'fire');

        $queries = $mock->queries();
        $this->assertStringStartsWith(
            'SELECT `id` FROM `comments`',
            $queries[0][0],
            'Для комментария блокирующий SELECT должен идти по comments'
        );
        // INSERT в reactions с kind=fire
        $this->assertTrue($mock->executedPrefix('INSERT INTO `reactions`'));
    }
}
