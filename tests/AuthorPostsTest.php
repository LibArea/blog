<?php

declare(strict_types=1);

use App\Models\EntryQuery;
use App\Services\Content\AuthorEntries;
use App\Services\Hooks\HookManager;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';
require_once __DIR__ . '/Support/SessionMock.php';

/**
 * Фильтр `author.posts`: плагин подменяет выборку и сортировку на странице
 * автора, сохраняя пагинацию ядра.
 */
final class AuthorPostsTest extends TestCase
{
    private function entries(): AuthorEntries
    {
        $db = new MockDatabase();
        $hooks = new HookManager();
        $moderators = new \App\Services\Security\SectionModerators(new \App\Models\SectionModerator($db));
        $gate = new \App\Services\Security\Gate(new \App\Models\UserQuery($db), new \App\Models\User($db), $moderators);
        $policy = new \App\Services\Security\ContentPolicy($gate, new \App\Models\Taxonomy($db), new \App\Models\EntryAuthor($db), $moderators);
        $auth = new \App\Services\Auth\AuthService(new SessionMock(), new \App\Models\UserQuery($db), new \App\Models\User($db), $hooks, $gate, SettingsFactory::make());
        $visibility = new \App\Services\Feed\FeedVisibility($auth, $hooks, $policy);

        return new AuthorEntries(new EntryQuery($db), $visibility);
    }

    public function testFilterReplacesFetchAndGetsAuthor(): void
    {
        $hooks = new HookManager();
        $author = ['id' => 7, 'username' => 'alice'];
        $seenAuthor = null;
        $seenArgs = null;

        $hooks->addFilter('author.entries', static function (callable $default, array $seen) use (&$seenAuthor, &$seenArgs): callable {
            $seenAuthor = $seen;

            return static function (int $limit, int $offset) use (&$seenArgs): array {
                $seenArgs = [$limit, $offset];

                return [[['id' => 1, 'title' => 'One']], 1];
            };
        });

        $fetch = $this->entries()->fetch($hooks, $author);
        $page = $fetch(5, 10);

        self::assertSame($author, $seenAuthor);
        self::assertSame([5, 10], $seenArgs);
        self::assertSame([[['id' => 1, 'title' => 'One']], 1], $page);
    }

    public function testNonCallableFilterFallsBackToDefault(): void
    {
        $hooks = new HookManager();
        $hooks->addFilter('author.entries', static fn (): string => 'not a callable');

        $fetch = $this->entries()->fetch($hooks, ['id' => 1, 'username' => 'bob']);

        self::assertIsCallable($fetch);
    }
}
