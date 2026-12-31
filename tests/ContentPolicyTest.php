<?php

declare(strict_types=1);

use App\Models\Db;
use App\Models\EntryAuthor;
use App\Models\SectionModerator;
use App\Models\Settings;
use App\Models\Taxonomy;
use App\Models\User;
use App\Models\UserQuery;
use App\Services\Content\EntryTypes;
use App\Services\Security\ContentPolicy;
use App\Services\Security\Gate;
use App\Services\Security\SectionModerators;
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

    private function policy(): ContentPolicy
    {
        $db = Db::adapter();
        $moderators = new SectionModerators(new SectionModerator($db));
        $gate = new Gate(new UserQuery($db), new User($db), $moderators);

        return new ContentPolicy($gate, new Taxonomy($db), new EntryAuthor($db), $moderators);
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
        $this->assertFalse($this->policy()->canManageType('post', $userId, $user));
        $this->assertTrue($this->policy()->canAccessTypeSection('post', $userId, $user));
        $this->assertFalse($this->policy()->canAccessTypeSection('page', $userId, $user));
        $this->assertTrue($this->policy()->canPublishType('post', 7, $userId, $user));
        $this->assertFalse($this->policy()->canPublishType('post', 8, $userId, $user));

        $post = $this->post(10, 1);
        $this->assertTrue($this->policy()->canModeratePost($post, $userId, $user));
        $this->assertTrue($this->policy()->canManagePost($post, $userId, $user));
        // Назначение модератора раздела действует только с контекстом категории,
        // а не как глобальное право типа.
        $this->assertFalse($this->policy()->canManageTypeOrEditContent('post', $userId, $user));
    }

    public function testContentCreateAllowsManagingOwnButNotModeration(): void
    {
        $this->setupDb();
        $userId = 900052;
        $user = $this->user($userId, 'author');

        $this->assertTrue($this->policy()->canCreateType('post', $userId, $user));
        $this->assertTrue($this->policy()->canAccessTypeSection('post', $userId, $user));
        $this->assertFalse($this->policy()->canManageType('post', $userId, $user));
        $this->assertFalse($this->policy()->canModeratePost($this->post(10, $userId), $userId, $user));

        $this->assertTrue($this->policy()->canManagePost($this->post(10, $userId), $userId, $user));
        $this->assertFalse($this->policy()->canManagePost($this->post(11, 1), $userId, $user));

        // Страницы закрыты правом page.manage: content.create их не открывает.
        $this->assertFalse($this->policy()->canCreateType('page', $userId, $user));
        $this->assertFalse($this->policy()->canAccessTypeSection('page', $userId, $user));
        $this->assertFalse($this->policy()->canManagePost($this->post(12, $userId, 'page'), $userId, $user));
        $this->assertFalse($this->policy()->canManageTypeOrEditContent('page', $userId, $user));
    }

    public function testAdminCanManageEverything(): void
    {
        $this->setupDb();
        $adminId = 900053;
        $admin = $this->user($adminId, 'admin');

        $this->assertTrue($this->policy()->canManageType('review', $adminId, $admin));
        $this->assertTrue($this->policy()->canModeratePost($this->post(10, 1, 'review'), $adminId, $admin));
        $this->assertTrue($this->policy()->canManagePost($this->post(10, 1, 'review'), $adminId, $admin));
        $this->assertTrue($this->policy()->canManageTypeOrEditContent('review', $adminId, $admin));
        $this->assertTrue($this->policy()->canCreateType('page', $adminId, $admin));
        $this->assertTrue($this->policy()->canAccessTypeSection('page', $adminId, $admin));
        $this->assertTrue($this->policy()->canManagePost($this->post(10, 1, 'page'), $adminId, $admin));
    }

    public function testUnverifiedAuthorCannotCreateOrManagePosts(): void
    {
        $this->setupDb();
        $userId = 900054;
        $user = $this->user($userId, 'author');
        $user['email_verified_at'] = null;

        $this->assertFalse($this->policy()->canCreateType('post', $userId, $user));
        $this->assertFalse($this->policy()->canAccessTypeSection('post', $userId, $user));
        $this->assertFalse($this->policy()->canManagePost($this->post(10, $userId), $userId, $user));
    }
}
