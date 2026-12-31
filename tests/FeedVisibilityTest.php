<?php

declare(strict_types=1);

use App\Models\Db;
use App\Models\SectionModerator;
use App\Models\Settings;
use App\Services\Content\EntryTypes;
use App\Services\Feed\FeedVisibility;
use App\Services\Hooks\HookManager;
use App\Services\Hooks\Hooks;
use App\Services\Security\Gate;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';
require_once __DIR__ . '/Support/SessionMock.php';

/**
 * Условие видимости записей в публичных лентах и списках: гость, читатель,
 * администратор и расширение хуком feed.visibility.
 */
final class FeedVisibilityTest extends TestCase
{
    protected function setUp(): void
    {
        Gate::clearCache();
        Settings::clearCache();
        SectionModerator::clearCache();
        Db::setAdapter(new MockDatabase());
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

    private function visibility(?HookManager $hooks = null): FeedVisibility
    {
        $db = Db::adapter();
        $moderators = new \App\Services\Security\SectionModerators(new SectionModerator($db));
        $gate = new Gate(new \App\Models\UserQuery($db), new \App\Models\User($db), $moderators);
        $policy = new \App\Services\Security\ContentPolicy($gate, new \App\Models\Taxonomy($db), new \App\Models\EntryAuthor($db), $moderators);
        $auth = new \App\Services\Auth\AuthService(new SessionMock(), new \App\Models\UserQuery($db), new \App\Models\User($db), $hooks ?? new HookManager(), $gate, SettingsFactory::make());

        return new FeedVisibility($auth, $hooks ?? new HookManager(), $policy);
    }

    /** @return array<string, mixed> */
    private function user(int $id, string $role = 'user'): array
    {
        return [
            'id' => $id,
            'role' => $role,
            'username' => 'u' . $id,
            'is_active' => 1,
            'deleted_at' => null,
        ];
    }

    public function testGuestSeesOnlyPublicAndPassword(): void
    {
        $condition = $this->visibility()->condition(null, FeedVisibility::SCOPE_FEED, new HookManager());

        self::assertStringContainsString("p.`visibility` IN ('public', 'password')", $condition['sql']);
        self::assertStringNotContainsString("'members'", $condition['sql']);
        self::assertStringNotContainsString("'private'", $condition['sql']);
        self::assertStringContainsString('p.`deleted_at` IS NULL', $condition['sql']);
        self::assertSame([], $condition['params']);
    }

    public function testReaderSeesMembersAndOwnPrivate(): void
    {
        $condition = $this->visibility()->condition($this->user(5), FeedVisibility::SCOPE_FEED, new HookManager());

        self::assertStringContainsString("p.`visibility` = 'members'", $condition['sql']);
        self::assertStringContainsString("p.`visibility` = 'private'", $condition['sql']);
        self::assertStringContainsString('p.`author_id` = ?', $condition['sql']);
        self::assertStringContainsString('entry_authors', $condition['sql']);
        self::assertSame([5, 5], $condition['params']);
    }

    public function testAdminSeesPrivatePostsOfManagedTypes(): void
    {
        $condition = $this->visibility()->condition($this->user(1, 'admin'), FeedVisibility::SCOPE_FEED, new HookManager());

        self::assertStringContainsString('p.`type` IN (', $condition['sql']);
        self::assertSame(1, $condition['params'][0]);
        self::assertSame(1, $condition['params'][1]);
        self::assertContains('post', $condition['params']);
    }

    public function testHookExtendsConditionAndParams(): void
    {
        $hooks = new HookManager();
        $seenScope = null;
        $hooks->addFilter(
            Hooks::FILTER_FEED_VISIBILITY,
            static function (array $condition, ?array $viewer, array $context) use (&$seenScope): array {
                $seenScope = $context['scope'] ?? null;
                $condition['sql'] = '(' . $condition['sql'] . ' OR p.`author_id` IN (?, ?))';
                $condition['params'] = [...$condition['params'], 7, 8];

                return $condition;
            }
        );

        $condition = $this->visibility()->condition(null, FeedVisibility::SCOPE_FEED, $hooks);

        self::assertSame('feed', $seenScope);
        self::assertStringContainsString('p.`author_id` IN (?, ?)', $condition['sql']);
        self::assertSame([7, 8], $condition['params']);
    }

    public function testInvalidHookResultIsIgnored(): void
    {
        $hooks = new HookManager();
        $hooks->addFilter(Hooks::FILTER_FEED_VISIBILITY, static fn (): string => 'oops');

        $condition = $this->visibility()->condition(null, FeedVisibility::SCOPE_FEED, $hooks);

        self::assertStringNotContainsString('oops', $condition['sql']);
        self::assertSame([], $condition['params']);
    }

    public function testHasRestrictedDetectsNonPublicPosts(): void
    {
        self::assertFalse(FeedVisibility::hasRestricted([
            ['visibility' => 'public'],
            ['visibility' => 'password'],
            ['visibility' => 'unlisted'],
        ]));
        self::assertTrue(FeedVisibility::hasRestricted([['visibility' => 'members']]));
        self::assertTrue(FeedVisibility::hasRestricted([['visibility' => 'private']]));
    }
}
