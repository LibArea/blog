<?php

declare(strict_types=1);

use App\Models\SectionModerator;
use App\Models\User;
use App\Models\UserQuery;
use App\Services\Content\EntryTypes;
use App\Services\Security\Gate;
use App\Services\Security\SectionModerators;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

/**
 * Контекст доступа `type` в $this->gate()->allows(): проверяется право самого типа,
 * а не переданный абстрактный capability.
 */
final class GateTypeContextTest extends TestCase
{
    private function gate(): Gate
    {
        $db = new MockDatabase();
        return new Gate(new UserQuery($db), new User($db), new SectionModerators(new SectionModerator($db)));
    }

    protected function setUp(): void
    {
        Gate::clearCache();

        EntryTypes::useTypes([
            'note' => EntryTypes::normalizeType('note', [
                'label' => 'Заметки',
                'route' => '/notes/{slug}',
                'template' => 'blog/page',
                'capability' => 'content.edit',
            ]),
            'review' => EntryTypes::normalizeType('review', [
                'label' => 'Отзывы',
                'route' => '/reviews/{slug}',
                'template' => 'blog/page',
                'capability' => 'settings.manage',
            ]),
            'comment_feed' => EntryTypes::normalizeType('comment_feed', [
                'label' => 'Комментарии типа',
                'route' => '/comment-feed/{slug}',
                'template' => 'blog/page',
                'capability' => 'comment.moderate',
            ]),
        ]);
    }

    protected function tearDown(): void
    {
        EntryTypes::useTypes(null);
        EntryTypes::forget();
        Gate::clearCache();
    }

    public function testContextChecksDeclaredTypeCapability(): void
    {
        $editor = $this->user(900011, 'editor');

        // Право типа note — content.edit, оно у редактора есть.
        $this->assertTrue($this->gate()->allows(900011, 'content.edit', $editor, ['type' => 'note']));

        // Тип review требует settings.manage, которого у редактора нет,
        // хотя переданный capability — content.edit.
        $this->assertFalse($this->gate()->allows(900011, 'content.edit', $editor, ['type' => 'review']));
    }

    public function testContextDoesNotTrustPassedCapability(): void
    {
        $editor = $this->user(900012, 'editor');

        // Важен только capability типа, а не переданный аргумент: у редактора
        // нет settings.manage, но тип note требует content.edit — доступ есть.
        $this->assertTrue($this->gate()->allows(900012, 'settings.manage', $editor, ['type' => 'note']));

        // И наоборот: переданный content.edit есть у редактора, но тип review
        // требует settings.manage — доступа нет.
        $this->assertFalse($this->gate()->allows(900012, 'content.edit', $editor, ['type' => 'review']));
    }

    public function testContextWorksForAnyDeclaredCapability(): void
    {
        $moderator = $this->user(900013, 'moderator');

        $this->assertTrue($this->gate()->allows(900013, 'content.edit', $moderator, ['type' => 'comment_feed']));
        $this->assertFalse($this->gate()->allows(900013, 'content.edit', $moderator, ['type' => 'note']));
    }

    public function testAdminGetsAnyTypeContext(): void
    {
        $admin = $this->user(900014, 'admin');

        $this->assertTrue($this->gate()->allows(900014, 'content.edit', $admin, ['type' => 'review']));
        $this->assertTrue($this->gate()->allows(900014, 'content.edit', $admin, ['type' => 'unknown_type']));
    }

    public function testInactiveAccountLosesTypeContext(): void
    {
        $inactive = $this->user(900015, 'editor');
        $inactive['is_active'] = 0;

        $this->assertFalse($this->gate()->allows(900015, 'content.edit', $inactive, ['type' => 'note']));
    }

    public function testCacheSeparatesPlainCheckAndContext(): void
    {
        $editor = $this->user(900016, 'editor');

        $this->assertTrue($this->gate()->allows(900016, 'content.edit', $editor));
        $this->assertFalse($this->gate()->allows(900016, 'content.edit', $editor, ['type' => 'review']));
        $this->assertTrue($this->gate()->allows(900016, 'content.edit', $editor));
        $this->assertTrue($this->gate()->allows(900016, 'content.edit', $editor, ['type' => 'note']));
    }

    public function testCacheSeparatesContextByType(): void
    {
        $editor = $this->user(900017, 'editor');

        $this->assertFalse($this->gate()->allows(900017, 'content.edit', $editor, ['type' => 'review']));
        $this->assertTrue($this->gate()->allows(900017, 'content.edit', $editor, ['type' => 'note']));
    }

    public function testUnverifiedEmailLosesTypeContext(): void
    {
        $unverified = $this->user(900018, 'editor');
        $unverified['email_verified_at'] = null;

        $this->assertFalse($this->gate()->allows(900018, 'content.edit', $unverified, ['type' => 'note']));
    }

    /**
     * @return array<string, mixed>
     */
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
}
