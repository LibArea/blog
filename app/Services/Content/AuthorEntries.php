<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Models\EntryQuery;
use App\Services\Feed\FeedVisibility;
use App\Services\Hooks\Hooks;
use App\Services\Hooks\HookManager;

/**
 * Выборка записей на странице автора.
 *
 * Плагин может подменить её фильтром `author.posts`: вернуть callable
 * `function (int $limit, int $offset): array{0: array<int, array<string, mixed>>, 1: int}`,
 * чтобы изменить сортировку или набор записей, сохранив пагинацию и шаблон.
 * Невалидное значение фильтра игнорируется — работает встроенная выборка.
 */
final class AuthorEntries
{
    public function __construct(
        private readonly EntryQuery $entryQuery,
        private readonly FeedVisibility $feedVisibility,
    ) {
    }

    /**
     * @param array<string, mixed> $author
     * @return callable(int, int): array{0: array<int, array<string, mixed>>, 1: int}
     */
    public function fetch(HookManager $hooks, array $author): callable
    {
        $condition = $this->feedVisibility->condition($this->feedVisibility->viewer(), FeedVisibility::SCOPE_AUTHOR, $hooks);

        $default = fn (int $limit, int $offset): array
            => $this->entryQuery->latestByAuthorPage((int) $author['id'], $limit, $offset, $condition);

        $filtered = $hooks->applyFilters(Hooks::FILTER_AUTHOR_ENTRIES, $default, $author);

        if (is_callable($filtered)) {
            /** @var callable(int, int): array{0: array<int, array<string, mixed>>, 1: int} $filtered */
            return $filtered;
        }

        return $default;
    }

    /**
     * Число опубликованных записей автора.
     *
     * Использует тот же fetch/фильтр, что и листинг, чтобы счётчик всегда
     * совпадал с реальным списком.
     *
     * @param array<string, mixed> $author
     */
    public function count(HookManager $hooks, array $author): int
    {
        $fetcher = $this->fetch($hooks, $author);

        return (int) $fetcher(1, 0)[1];
    }
}
