<?php

declare(strict_types=1);

use App\Models\Db;
use App\Models\SectionModerator;
use App\Models\Settings;
use App\Models\User;
use App\Models\UserQuery;
use App\Services\Content\EntryTypes;
use App\Services\Security\Gate;
use App\Services\Security\SectionModerators;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

/**
 * Модераторы разделов: назначения в таблице section_moderators и контекст
 * `category` в Gate.
 */
final class SectionModeratorsTest extends TestCase
{
    protected function setUp(): void
    {
        Gate::clearCache();
        Settings::clearCache();
        SectionModerator::clearCache();
    }

    protected function tearDown(): void
    {
        EntryTypes::useTypes(null);
        EntryTypes::forget();
        Db::setAdapter(null);
        Settings::clearCache();
        SectionModerator::clearCache();
        Gate::clearCache();
    }

    private function gate(): Gate
    {
        return new Gate(new UserQuery(Db::adapter()), new User(Db::adapter()), $this->moderators());
    }

    private function moderators(): SectionModerators
    {
        return new SectionModerators(new SectionModerator(Db::adapter()));
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function withRows(array $rows): void
    {
        Db::setAdapter((new MockDatabase())->rowsForPrefix(
            'SELECT `user_id`, `category_id` FROM `section_moderators`',
            $rows
        ));
        SectionModerator::clearCache();
    }

    /** @param array<int, list<int>> $map userId => categoryIds */
    private function withModerators(array $map): void
    {
        $rows = [];
        foreach ($map as $userId => $categoryIds) {
            foreach ($categoryIds as $categoryId) {
                $rows[] = ['user_id' => (int) $userId, 'category_id' => (int) $categoryId];
            }
        }

        $this->withRows($rows);
    }

    /** @return array<string, mixed> */
    private function user(int $id, string $role): array
    {
        return [
            'id' => $id,
            'role' => $role,
            'username' => 'u' . $id,
            'is_active' => 1,
            'email_verified_at' => '2026-01-01 00:00:00',
            'deleted_at' => null,
        ];
    }

    private function reviewType(): void
    {
        EntryTypes::useTypes([
            'review' => EntryTypes::normalizeType('review', [
                'route' => '/reviews/{slug}',
                'template' => 'blog/page',
                'capability' => 'settings.manage',
            ]),
        ]);
    }

    /** @return list<array{0:string,1:list<mixed>}> */
    private function queriesByPrefix(MockDatabase $mock, string $prefix): array
    {
        return array_values(array_filter(
            $mock->queries(),
            static fn (array $query): bool => str_starts_with($query[0], $prefix)
        ));
    }

    public function testParsesAssignments(): void
    {
        $this->withRows([
            ['user_id' => 42, 'category_id' => 9],
            ['user_id' => 42, 'category_id' => 7],
            ['user_id' => 42, 'category_id' => 7],
            ['user_id' => 0, 'category_id' => 7],
            ['user_id' => 43, 'category_id' => 0],
        ]);

        $this->assertSame([42 => [9, 7]], $this->moderators()->all());
        $this->assertSame([9, 7], $this->moderators()->categoriesOf(42));
        $this->assertSame([], $this->moderators()->categoriesOf(43));
        $this->assertTrue($this->moderators()->isModerator(42, 7));
        $this->assertFalse($this->moderators()->isModerator(42, 8));
    }

    public function testSectionModeratorGetsTypeCapabilityInOwnCategory(): void
    {
        $this->withModerators([900031 => [7]]);
        $this->reviewType();
        $editor = $this->user(900031, 'editor');

        // Глобально права settings.manage у редактора нет.
        $this->assertFalse($this->gate()->allows(900031, 'content.edit', $editor, ['type' => 'review']));

        // В своём разделе — есть (id категории можно передать числом или строкой).
        $this->assertTrue($this->gate()->allows(900031, 'content.edit', $editor, ['type' => 'review', 'category' => 7]));
        $this->assertTrue($this->gate()->allows(900031, 'content.edit', $editor, ['type' => 'review', 'category' => '7']));

        // В чужом разделе — нет.
        $this->assertFalse($this->gate()->allows(900031, 'content.edit', $editor, ['type' => 'review', 'category' => 8]));
    }

    public function testSectionModeratorIsLimitedToContentCapabilitiesWithoutType(): void
    {
        $this->withModerators([900032 => [7]]);
        $editor = $this->user(900032, 'editor');

        $this->assertTrue($this->gate()->allows(900032, 'content.edit', $editor, ['category' => 7]));
        $this->assertTrue($this->gate()->allows(900032, 'comment.moderate', $editor, ['category' => 7]));
        $this->assertFalse($this->gate()->allows(900032, 'settings.manage', $editor, ['category' => 7]));
        $this->assertFalse($this->gate()->allows(900032, 'user.manage', $editor, ['category' => 7]));
    }

    public function testNonModeratorIsNotGrantedByCategory(): void
    {
        $this->withModerators([900033 => [7]]);
        $moderator = $this->user(900034, 'moderator');

        $this->assertFalse($this->gate()->allows(900034, 'content.edit', $moderator, ['category' => 7]));
    }

    public function testAdminGetsCategoryContextAnyway(): void
    {
        $this->withModerators([]);
        $admin = $this->user(900035, 'admin');

        $this->assertTrue($this->gate()->allows(900035, 'content.edit', $admin, ['type' => 'review', 'category' => 99]));
    }

    public function testCacheSeparatesCategoryAndPlainContext(): void
    {
        $this->withModerators([900036 => [7]]);
        $this->reviewType();
        $editor = $this->user(900036, 'editor');

        $this->assertFalse($this->gate()->allows(900036, 'content.edit', $editor, ['type' => 'review']));
        $this->assertTrue($this->gate()->allows(900036, 'content.edit', $editor, ['type' => 'review', 'category' => 7]));
        $this->assertFalse($this->gate()->allows(900036, 'content.edit', $editor, ['type' => 'review']));
        $this->assertFalse($this->gate()->allows(900036, 'content.edit', $editor, ['type' => 'review', 'category' => 8]));
    }

    public function testUsersForCategoryAndReplacingModerators(): void
    {
        $this->withModerators([10 => [7, 9], 11 => [9], 12 => [7]]);
        $this->assertSame([10, 12], $this->moderators()->usersForCategory(7));
        $this->assertSame([10, 11], $this->moderators()->usersForCategory(9));
        $this->assertSame([], $this->moderators()->usersForCategory(99));

        $mock = new MockDatabase();
        $mock->rowsForPrefix('SELECT `user_id`, `category_id` FROM `section_moderators`', [
            ['user_id' => 10, 'category_id' => 7],
            ['user_id' => 10, 'category_id' => 9],
            ['user_id' => 11, 'category_id' => 9],
            ['user_id' => 12, 'category_id' => 7],
        ]);
        Db::setAdapter($mock);
        SectionModerator::clearCache();

        $this->moderators()->setUsersForCategory(7, [11, '11', 0, -2]);

        $deletes = $this->queriesByPrefix($mock, 'DELETE FROM `section_moderators` WHERE `category_id` = ?');
        $this->assertCount(1, $deletes);
        $this->assertSame([7], $deletes[0][1]);

        $inserts = $this->queriesByPrefix($mock, 'INSERT IGNORE INTO `section_moderators`');
        $this->assertCount(1, $inserts);
        $this->assertSame([11, 7], $inserts[0][1]);

        $mockEmpty = new MockDatabase();
        $mockEmpty->rowsForPrefix('SELECT `user_id`, `category_id` FROM `section_moderators`', [
            ['user_id' => 10, 'category_id' => 7],
        ]);
        Db::setAdapter($mockEmpty);
        SectionModerator::clearCache();

        $this->moderators()->setUsersForCategory(7, []);

        $this->assertCount(
            1,
            $this->queriesByPrefix($mockEmpty, 'DELETE FROM `section_moderators` WHERE `category_id` = ?')
        );
        $this->assertCount(0, $this->queriesByPrefix($mockEmpty, 'INSERT IGNORE INTO `section_moderators`'));
    }

    public function testSetForUserPersistsNormalizedAssignments(): void
    {
        $mock = new MockDatabase();
        Db::setAdapter($mock);
        SectionModerator::clearCache();

        $this->moderators()->setForUser(900037, [7, '7', 0, -3, 9]);

        $deletes = $this->queriesByPrefix($mock, 'DELETE FROM `section_moderators` WHERE `user_id` = ?');
        $this->assertCount(1, $deletes);
        $this->assertSame([900037], $deletes[0][1]);

        $inserts = $this->queriesByPrefix($mock, 'INSERT IGNORE INTO `section_moderators`');
        $this->assertSame([[900037, 7], [900037, 9]], array_map(static fn (array $q): array => $q[1], $inserts));
    }
}
