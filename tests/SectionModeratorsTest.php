<?php

declare(strict_types=1);

use App\Models\Db;
use App\Models\Settings;
use App\Services\Content\PostTypes;
use App\Services\Security\Gate;
use App\Services\Security\SectionModerators;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

/**
 * Модераторы разделов: назначение категорий и контекст `category` в Gate.
 */
final class SectionModeratorsTest extends TestCase
{
    protected function setUp(): void
    {
        Gate::clearCache();
        Settings::clearCache();
    }

    protected function tearDown(): void
    {
        PostTypes::useTypes(null);
        PostTypes::forget();
        Db::setAdapter(null);
        Settings::clearCache();
        Gate::clearCache();
    }

    /** @param array<string, mixed> $map */
    private function withModerators(array $map): void
    {
        Db::setAdapter((new MockDatabase())->rowsForPrefix(
            'SELECT `setting_key`',
            [['setting_key' => SectionModerators::KEY, 'setting_value' => (string) json_encode($map)]]
        ));
    }

    /** @return array<string, mixed> */
    private function user(int $id, string $role): array
    {
        return [
            'id' => $id,
            'role' => $role,
            'username' => 'u' . $id,
            'is_active' => 1,
            'deleted_at' => null,
        ];
    }

    private function reviewType(): void
    {
        PostTypes::useTypes([
            'review' => PostTypes::normalizeType('review', [
                'route' => '/reviews/{slug}',
                'template' => 'blog/page',
                'capability' => 'settings.manage',
            ]),
        ]);
    }

    public function testParsesAssignments(): void
    {
        $this->withModerators(['42' => [7, '7', 0, -1, '9'], 'bad' => 'x', '0' => [1], '43' => []]);

        $this->assertSame([42 => [7, 9]], SectionModerators::all());
        $this->assertSame([7, 9], SectionModerators::categoriesOf(42));
        $this->assertSame([], SectionModerators::categoriesOf(43));
        $this->assertTrue(SectionModerators::isModerator(42, 7));
        $this->assertFalse(SectionModerators::isModerator(42, 8));
    }

    public function testSectionModeratorGetsTypeCapabilityInOwnCategory(): void
    {
        $this->withModerators(['900031' => [7]]);
        $this->reviewType();
        $editor = $this->user(900031, 'editor');

        // Глобально права settings.manage у редактора нет.
        $this->assertFalse(Gate::allows(900031, 'content.edit', $editor, ['type' => 'review']));

        // В своём разделе — есть (id категории можно передать числом или строкой).
        $this->assertTrue(Gate::allows(900031, 'content.edit', $editor, ['type' => 'review', 'category' => 7]));
        $this->assertTrue(Gate::allows(900031, 'content.edit', $editor, ['type' => 'review', 'category' => '7']));

        // В чужом разделе — нет.
        $this->assertFalse(Gate::allows(900031, 'content.edit', $editor, ['type' => 'review', 'category' => 8]));
    }

    public function testSectionModeratorIsLimitedToContentCapabilitiesWithoutType(): void
    {
        $this->withModerators(['900032' => [7]]);
        $editor = $this->user(900032, 'editor');

        $this->assertTrue(Gate::allows(900032, 'content.edit', $editor, ['category' => 7]));
        $this->assertTrue(Gate::allows(900032, 'comment.moderate', $editor, ['category' => 7]));
        $this->assertFalse(Gate::allows(900032, 'settings.manage', $editor, ['category' => 7]));
        $this->assertFalse(Gate::allows(900032, 'user.manage', $editor, ['category' => 7]));
    }

    public function testNonModeratorIsNotGrantedByCategory(): void
    {
        $this->withModerators(['900033' => [7]]);
        $moderator = $this->user(900034, 'moderator');

        $this->assertFalse(Gate::allows(900034, 'content.edit', $moderator, ['category' => 7]));
    }

    public function testAdminGetsCategoryContextAnyway(): void
    {
        $this->withModerators([]);
        $admin = $this->user(900035, 'admin');

        $this->assertTrue(Gate::allows(900035, 'content.edit', $admin, ['type' => 'review', 'category' => 99]));
    }

    public function testCacheSeparatesCategoryAndPlainContext(): void
    {
        $this->withModerators(['900036' => [7]]);
        $this->reviewType();
        $editor = $this->user(900036, 'editor');

        $this->assertFalse(Gate::allows(900036, 'content.edit', $editor, ['type' => 'review']));
        $this->assertTrue(Gate::allows(900036, 'content.edit', $editor, ['type' => 'review', 'category' => 7]));
        $this->assertFalse(Gate::allows(900036, 'content.edit', $editor, ['type' => 'review']));
        $this->assertFalse(Gate::allows(900036, 'content.edit', $editor, ['type' => 'review', 'category' => 8]));
    }

    public function testUsersForCategoryAndReplacingModerators(): void
    {
        $this->withModerators(['10' => [7, 9], '11' => [9], '12' => [7]]);
        $this->assertSame([10, 12], SectionModerators::usersForCategory(7));
        $this->assertSame([10, 11], SectionModerators::usersForCategory(9));
        $this->assertSame([], SectionModerators::usersForCategory(99));

        $mock = new MockDatabase();
        $mock->rowsForPrefix('SELECT `setting_key`', [
            ['setting_key' => SectionModerators::KEY, 'setting_value' => (string) json_encode(['10' => [7, 9], '11' => [9], '12' => [7]])],
        ]);
        Db::setAdapter($mock);
        Settings::clearCache();

        SectionModerators::setUsersForCategory(7, [11, '11', 0, -2]);

        $inserts = array_values(array_filter(
            $mock->queries(),
            static fn (array $query): bool => str_starts_with($query[0], 'INSERT INTO `settings`')
        ));
        $this->assertCount(1, $inserts);
        $this->assertSame('{"10":[9],"11":[7,9]}', $inserts[0][1][1]);

        $mockEmpty = new MockDatabase();
        $mockEmpty->rowsForPrefix('SELECT `setting_key`', [
            ['setting_key' => SectionModerators::KEY, 'setting_value' => (string) json_encode(['10' => [7, 9]])],
        ]);
        Db::setAdapter($mockEmpty);
        Settings::clearCache();

        SectionModerators::setUsersForCategory(7, []);

        $inserts = array_values(array_filter(
            $mockEmpty->queries(),
            static fn (array $query): bool => str_starts_with($query[0], 'INSERT INTO `settings`')
        ));
        $this->assertCount(1, $inserts);
        $this->assertSame('{"10":[9]}', $inserts[0][1][1]);
    }

    public function testSetForUserPersistsNormalizedAssignments(): void
    {
        $mock = new MockDatabase();
        Db::setAdapter($mock);

        SectionModerators::setForUser(900037, [7, '7', 0, -3, 9]);

        $inserts = array_values(array_filter(
            $mock->queries(),
            static fn (array $query): bool => str_starts_with($query[0], 'INSERT INTO `settings`')
        ));
        $this->assertCount(1, $inserts);
        $this->assertSame('{"900037":[7,9]}', $inserts[0][1][1]);

        $mockEmpty = new MockDatabase();
        Db::setAdapter($mockEmpty);
        SectionModerators::setForUser(900037, []);

        $inserts = array_values(array_filter(
            $mockEmpty->queries(),
            static fn (array $query): bool => str_starts_with($query[0], 'INSERT INTO `settings`')
        ));
        $this->assertCount(1, $inserts);
        $this->assertSame('{}', $inserts[0][1][1]);
    }
}
