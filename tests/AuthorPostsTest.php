<?php

declare(strict_types=1);

use App\Services\Content\AuthorEntries;
use App\Services\Hooks\HookManager;
use PHPUnit\Framework\TestCase;

/**
 * Фильтр `author.posts`: плагин подменяет выборку и сортировку на странице
 * автора, сохраняя пагинацию ядра.
 */
final class AuthorPostsTest extends TestCase
{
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

        $fetch = AuthorEntries::fetch($hooks, $author);
        $page = $fetch(5, 10);

        self::assertSame($author, $seenAuthor);
        self::assertSame([5, 10], $seenArgs);
        self::assertSame([[['id' => 1, 'title' => 'One']], 1], $page);
    }

    public function testNonCallableFilterFallsBackToDefault(): void
    {
        $hooks = new HookManager();
        $hooks->addFilter('author.entries', static fn (): string => 'not a callable');

        $fetch = AuthorEntries::fetch($hooks, ['id' => 1, 'username' => 'bob']);

        self::assertIsCallable($fetch);
    }
}
