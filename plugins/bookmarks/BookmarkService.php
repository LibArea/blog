<?php

declare(strict_types=1);

namespace Plugins\Bookmarks;

use App\Models\Db;
use App\Models\EntryContent;
use App\Services\Feed\FeedQuery;
use App\Services\Feed\FeedVisibility;

/**
 * Личные закладки читателя («Читать позже»).
 *
 * Таблица `user_bookmarks` универсальная: закладка привязана к паре
 * (target_type, target_id), поэтому позже можно добавлять закладки
 * на другие сущности без изменения схемы. Сейчас используется тип `post`.
 * Выборка страницы закладок идёт через общий FeedQuery/FeedVisibility:
 * учитываются статус публикации, видимость, удаление и язык контента,
 * как в остальных лентах.
 */
final class BookmarkService
{
    public function __construct(
        private readonly FeedVisibility $feedVisibility,
        private readonly FeedQuery $feedQuery,
        private readonly EntryContent $entryContent,
    ) {
    }

    /** Тип сущности по умолчанию — запись блога (posts.id). */
    public const TYPE_ENTRY = 'entry';

    /** Старое имя константы сохранено как алиас. */
    public const TYPE_POST = self::TYPE_ENTRY;

    /** @return array<int, true> ID объектов типа в закладках пользователя (ключ — target_id). */
    public function idsForUser(int $userId, string $type = self::TYPE_POST): array
    {
        if ($userId < 1) {
            return [];
        }

        $type = self::normalizeType($type);
        $rows = (array) Db::run(
            'SELECT `target_id` FROM `user_bookmarks` WHERE `user_id` = ? AND `target_type` = ?',
            [$userId, $type]
        )->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            $targetId = (int) ($row['target_id'] ?? 0);
            if ($targetId > 0) {
                $out[$targetId] = true;
            }
        }

        return $out;
    }

    public function isBookmarked(int $userId, int $targetId, string $type = self::TYPE_POST): bool
    {
        if ($userId < 1 || $targetId < 1) {
            return false;
        }

        return (bool) Db::run(
            'SELECT 1 FROM `user_bookmarks` WHERE `user_id` = ? AND `target_type` = ? AND `target_id` = ? LIMIT 1',
            [$userId, self::normalizeType($type), $targetId]
        )->fetchColumn();
    }

    /** Переключить закладку; вернуть true, если объект теперь в закладках. */
    public function toggle(int $userId, int $targetId, string $type = self::TYPE_POST): bool
    {
        if ($userId < 1 || $targetId < 1) {
            return false;
        }

        $type = self::normalizeType($type);
        if ($this->isBookmarked($userId, $targetId, $type)) {
            $this->remove($userId, $targetId, $type);

            return false;
        }

        $this->add($userId, $targetId, $type);

        return true;
    }

    public function add(int $userId, int $targetId, string $type = self::TYPE_POST): void
    {
        if ($userId < 1 || $targetId < 1) {
            return;
        }

        Db::run(
            'INSERT IGNORE INTO `user_bookmarks` (`user_id`, `target_type`, `target_id`, `created_at`) VALUES (?, ?, ?, NOW())',
            [$userId, self::normalizeType($type), $targetId]
        );
    }

    public function remove(int $userId, int $targetId, string $type = self::TYPE_POST): void
    {
        if ($userId < 1 || $targetId < 1) {
            return;
        }

        Db::run(
            'DELETE FROM `user_bookmarks` WHERE `user_id` = ? AND `target_type` = ? AND `target_id` = ?',
            [$userId, self::normalizeType($type), $targetId]
        );
    }

    /** Убрать закладки на удалённый объект указанного типа. */
    public function deleteForTarget(string $type, int $targetId): void
    {
        if ($targetId > 0) {
            Db::run(
                'DELETE FROM `user_bookmarks` WHERE `target_type` = ? AND `target_id` = ?',
                [self::normalizeType($type), $targetId]
            );
        }
    }

    /** Убрать закладки на удалённую запись (совместимый алиас). */
    public function deleteForPost(int $postId): void
    {
        $this->deleteForTarget(self::TYPE_POST, $postId);
    }

    /**
     * Страница закладок читателя. Сейчас поддерживает тип `post`;
     * для остальных типов возвращает пустой результат (точка расширения).
     *
     * @param array<string, mixed> $viewer
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public function page(int $userId, array $viewer, int $limit, int $offset, string $type = self::TYPE_POST): array
    {
        if ($userId < 1) {
            return [[], 0];
        }

        if (self::normalizeType($type) !== self::TYPE_POST) {
            return [[], 0];
        }

        $condition = $this->feedVisibility->condition($viewer, FeedVisibility::SCOPE_FEED);
        [$rows, $total] = $this->feedQuery->page(
            $condition,
            $limit,
            $offset,
            "INNER JOIN `user_bookmarks` b ON b.`target_id` = p.`id` AND b.`target_type` = ? AND b.`user_id` = ?",
            [self::TYPE_POST, $userId],
            'b.`created_at` DESC, p.`id` DESC'
        );

        return [$this->entryContent->decorate($rows, $viewer), $total];
    }

    /** Привести тип сущности к безопасному виду (латиница, цифры, дефис, подчёркивание). */
    private static function normalizeType(string $type): string
    {
        $type = strtolower(trim($type));
        if ($type === 'post') {
            return self::TYPE_ENTRY;
        }

        return preg_match('/^[a-z0-9_-]{1,32}$/', $type) === 1 ? $type : self::TYPE_ENTRY;
    }
}
