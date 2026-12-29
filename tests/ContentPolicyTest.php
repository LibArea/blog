<?php

declare(strict_types=1);

use App\Models\Db;
use App\Models\SectionModerator;
use App\Models\Settings;
use App\Services\Content\EntryTypes;
use App\Services\Security\ContentPolicy;
use App\Services\Security\Gate;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

/**
 * Единая политика доступа к контенту: права типа, content.create,
 * модератор раздела и владение/соавторство записи.
 */
final class ContentPolicyTest extends TestCase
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

    /** @return array<string, mixed> */
    private function post(int $id, int $authorId, string $type = 'post'): array
    {
        return [
            'id' => $id,
            'type' => $type,
            'author_id' => $authorId,
            'status' => 'pending',
            'visibility' => 'public',
        ];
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

    private function setupDb(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForPrefix('SELECT `user_id`, `category_id` FROM `section_moderators`', [
            ['user_id' => 900051, 'category_id' => 7],
        ]);
        $mock->rowsForPrefix('SELECT t.`id`', [['id' => 7]]);
        $mock->rowsForPrefix('SELECT `setting_key`', [
            [
                'setting_key' => 'roles.custom',
                'setting_value' => (string) json_encode([
                    'author' => ['name' => 'Автор', 'capabilities' => ['content.create']],
                ], JSON_UNESCAPED_UNICODE),
            ],
        ]);

        Db::setAdapter($mock);
    }

    public function testSectionModeratorRights(): void
    {
        $this->setupDb();
        $userId = 900051;
        $user = $this->user($userId, 'user');

        // Глобальных прав у роли user нет, но в своём разделе — есть.
        $this->assertFalse(ContentPolicy::canManageType('post', $userId, $user));
        $this->assertTrue(ContentPolicy::canAccessTypeSection('post', $userId, $user));
        $this->assertFalse(ContentPolicy::canAccessTypeSection('page', $userId, $user));
        $this->assertTrue(ContentPolicy::canPublishType('post', 7, $userId, $user));
        $this->assertFalse(ContentPolicy::canPublishType('post', 8, $userId, $user));

        $post = $this->post(10, 1);
        $this->assertTrue(ContentPolicy::canModeratePost($post, $userId, $user));
        $this->assertTrue(ContentPolicy::canManagePost($post, $userId, $user));
        // Назначение модератора раздела действует только с контекстом категории,
        // а не как глобальное право типа.
        $this->assertFalse(ContentPolicy::canManageTypeOrEditContent('post', $userId, $user));
    }

    public function testContentCreateAllowsManagingOwnButNotModeration(): void
    {
        $this->setupDb();
        $userId = 900052;
        $user = $this->user($userId, 'author');

        $this->assertTrue(ContentPolicy::canCreateType('post', $userId, $user));
        $this->assertTrue(ContentPolicy::canAccessTypeSection('post', $userId, $user));
        $this->assertFalse(ContentPolicy::canManageType('post', $userId, $user));
        $this->assertFalse(ContentPolicy::canModeratePost($this->post(10, $userId), $userId, $user));

        $this->assertTrue(ContentPolicy::canManagePost($this->post(10, $userId), $userId, $user));
        $this->assertFalse(ContentPolicy::canManagePost($this->post(11, 1), $userId, $user));

        // Страницы закрыты правом page.manage: content.create их не открывает.
        $this->assertFalse(ContentPolicy::canCreateType('page', $userId, $user));
        $this->assertFalse(ContentPolicy::canAccessTypeSection('page', $userId, $user));
        $this->assertFalse(ContentPolicy::canManagePost($this->post(12, $userId, 'page'), $userId, $user));
        $this->assertFalse(ContentPolicy::canManageTypeOrEditContent('page', $userId, $user));
    }

    public function testAdminCanManageEverything(): void
    {
        $this->setupDb();
        $adminId = 900053;
        $admin = $this->user($adminId, 'admin');

        $this->assertTrue(ContentPolicy::canManageType('review', $adminId, $admin));
        $this->assertTrue(ContentPolicy::canModeratePost($this->post(10, 1, 'review'), $adminId, $admin));
        $this->assertTrue(ContentPolicy::canManagePost($this->post(10, 1, 'review'), $adminId, $admin));
        $this->assertTrue(ContentPolicy::canManageTypeOrEditContent('review', $adminId, $admin));
        $this->assertTrue(ContentPolicy::canCreateType('page', $adminId, $admin));
        $this->assertTrue(ContentPolicy::canAccessTypeSection('page', $adminId, $admin));
        $this->assertTrue(ContentPolicy::canManagePost($this->post(10, 1, 'page'), $adminId, $admin));
    }

    public function testUnverifiedAuthorCannotCreateOrManagePosts(): void
    {
        $this->setupDb();
        $userId = 900054;
        $user = $this->user($userId, 'author');
        $user['email_verified_at'] = null;

        $this->assertFalse(ContentPolicy::canCreateType('post', $userId, $user));
        $this->assertFalse(ContentPolicy::canAccessTypeSection('post', $userId, $user));
        $this->assertFalse(ContentPolicy::canManagePost($this->post(10, $userId), $userId, $user));
    }
}
