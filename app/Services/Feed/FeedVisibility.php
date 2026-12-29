<?php

declare(strict_types=1);

namespace App\Services\Feed;

use App\Bootstrap\BaseContainer;
use App\Models\PublishedScope;
use App\Services\Content\EntryAccess;
use App\Services\Content\EntryTypes;
use App\Services\Hooks\HookManager;
use App\Services\Hooks\Hooks;
use App\Services\Security\ContentPolicy;

/**
 * Условие видимости записей в публичных лентах и списках.
 *
 * Гость видит публичные и парольные записи (парольная показывается заголовком
 * с пометкой, как в WP), авторизованный — ещё и «только зарегистрированным»,
 * автор/соавтор/администратор — свои приватные и приватные доступных ему типов.
 * Записи «по прямой ссылке» (unlisted) в списки не попадают никогда.
 *
 * Условие можно расширить хуком `feed.visibility`: плагин получает SQL-фрагмент
 * с плейсхолдерами и массив параметров и возвращает изменённые (например,
 * добавляет записи авторов из подписок).
 */
final class FeedVisibility
{
    public const SCOPE_FEED = 'feed';

    public const SCOPE_CATEGORY = 'category';

    public const SCOPE_TAG = 'tag';

    public const SCOPE_AUTHOR = 'author';

    public const SCOPE_SEARCH = 'search';

    public const SCOPE_ARCHIVE = 'archive';

    public const SCOPE_TYPE = 'type';

    /**
     * Текущий посетитель или null для гостя; вне запроса (тесты) — тоже null.
     *
     * @return array<string, mixed>|null
     */
    public static function viewer(): ?array
    {
        try {
            $auth = BaseContainer::instance()->auth();

            return $auth->check() ? $auth->user() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Условие выборки записей для зрителя.
     *
     * Возвращает SQL-фрагмент с алиасом `p` (без `WHERE` и без ограничения типа)
     * и параметры к нему. Готовое условие можно передать в выборки EntryQuery,
     * Taxonomy, EntrySearch, EntryArchive или в свой провайдер ленты.
     *
     * @param array<string, mixed>|null $viewer
     * @param ?HookManager $hooks null — хуки из контейнера (в юнит-тестах без контейнера их нет)
     * @return array{sql: string, params: array<int, mixed>}
     */
    public static function condition(?array $viewer, string $scope = self::SCOPE_FEED, ?HookManager $hooks = null): array
    {
        $sql = PublishedScope::where('p', null, false);
        $params = [];

        $visibility = "p.`visibility` IN ('" . EntryAccess::PUBLIC . "', '" . EntryAccess::PASSWORD . "')";
        $userId = $viewer !== null ? (int) ($viewer['id'] ?? 0) : 0;

        if ($viewer !== null && $userId > 0) {
            $visibility .= " OR p.`visibility` = '" . EntryAccess::MEMBERS . "'";

            $private = [
                'p.`author_id` = ?',
                "EXISTS (SELECT 1 FROM `entry_authors` pa WHERE pa.`entry_id` = p.`id` AND pa.`user_id` = ?)",
            ];
            $params[] = $userId;
            $params[] = $userId;

            $managedTypes = self::managedTypes($viewer, $userId);
            if ($managedTypes !== []) {
                $private[] = 'p.`type` IN (' . implode(', ', array_fill(0, count($managedTypes), '?')) . ')';
                foreach ($managedTypes as $type) {
                    $params[] = $type;
                }
            }

            $visibility .= " OR (p.`visibility` = '" . EntryAccess::PRIVATE . "' AND (" . implode(' OR ', $private) . '))';
        }

        $sql .= "\n               AND (" . $visibility . ')';

        return self::applyFilter(['sql' => $sql, 'params' => $params], $viewer, $scope, $hooks);
    }

    /**
     * Есть ли среди записей непубличные (кроме парольных) — такие списки
     * зависят от зрителя и не должны индексироваться.
     *
     * @param array<int, array<string, mixed>> $entries
     */
    public static function hasRestricted(array $entries): bool
    {
        foreach ($entries as $entry) {
            $visibility = EntryAccess::normalizeVisibility((string) ($entry['visibility'] ?? EntryAccess::PUBLIC));
            if (!in_array($visibility, [EntryAccess::PUBLIC, EntryAccess::UNLISTED, EntryAccess::PASSWORD], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Типы, чьи приватные записи пользователь видит по праву (как EntryAccess::canManage).
     *
     * @param array<string, mixed> $viewer
     * @return list<string>
     */
    private static function managedTypes(array $viewer, int $userId): array
    {
        $types = ['post'];
        foreach (EntryTypes::publicTypes() as $type => $config) {
            $types[] = (string) $type;
        }

        $managed = [];
        foreach (array_values(array_unique($types)) as $type) {
            if (ContentPolicy::canManageTypeOrEditContent($type, $userId, $viewer)) {
                $managed[] = $type;
            }
        }

        return $managed;
    }

    /**
     * @param array{sql: string, params: array<int, mixed>} $condition
     * @param array<string, mixed>|null $viewer
     * @return array{sql: string, params: array<int, mixed>}
     */
    private static function applyFilter(array $condition, ?array $viewer, string $scope, ?HookManager $hooks): array
    {
        $hooks ??= self::hooks();
        if ($hooks === null) {
            return $condition;
        }

        $filtered = $hooks->applyFilters(Hooks::FILTER_FEED_VISIBILITY, $condition, $viewer, ['scope' => $scope]);
        if (!is_array($filtered)) {
            return $condition;
        }

        $sql = $filtered['sql'] ?? null;
        $params = $filtered['params'] ?? null;
        if (!is_string($sql) || !is_array($params)) {
            return $condition;
        }

        return ['sql' => $sql, 'params' => array_values($params)];
    }

    private static function hooks(): ?HookManager
    {
        try {
            return BaseContainer::instance()->hooks();
        } catch (\Throwable) {
            return null;
        }
    }
}
