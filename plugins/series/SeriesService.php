<?php

declare(strict_types=1);

namespace Plugins\Series;

use App\Bootstrap\ContainerFactory;
use App\Models\Db;
use App\Models\Entry;
use App\Models\EntryAuthor;
use App\Models\EntryQuery;
use App\Services\Security\Gate;

/**
 * Серии статей: сущность серии, привязка записей и проверки доступа.
 *
 * Серия принадлежит автору (`owner_id`). Управлять выбором чужой серии
 * может администратор/редактор с правом content.edit или участник серии
 * (автор/соавтор одной из её записей).
 */
final class SeriesService
{
    public const TABLE = 'series';

    public const LINK_TABLE = 'entry_series';

    /**
     * Доступные пользователю серии.
     *
     * При $all = true возвращаются все серии (администратор/редактор).
     *
     * @return list<array{id:int,slug:string,title:string,owner_id:int,count:int}>
     */
    public static function listForUser(int $userId, bool $all = false): array
    {
        if (!$all && $userId < 1) {
            return [];
        }

        // Серии — инструмент для статей блога: другие типы записей сюда не входят.
        $sql = "SELECT s.`id`, s.`slug`, s.`title`, s.`owner_id`, COUNT(p.`id`) AS `posts_count`
                FROM `" . self::TABLE . "` s
                LEFT JOIN `" . self::LINK_TABLE . "` ps ON ps.`series_id` = s.`id`
                LEFT JOIN `entries` p ON p.`id` = ps.`entry_id`
                    AND p.`deleted_at` IS NULL AND p.`type` = 'post'";

        $params = [];
        if (!$all) {
            $sql .= "
                WHERE s.`owner_id` = ?
                   OR EXISTS (
                       SELECT 1
                       FROM `" . self::LINK_TABLE . "` ps_own
                       JOIN `entries` p_own ON p_own.`id` = ps_own.`entry_id` AND p_own.`deleted_at` IS NULL
                       LEFT JOIN `entry_authors` pa ON pa.`entry_id` = p_own.`id`
                       WHERE ps_own.`series_id` = s.`id`
                         AND (p_own.`author_id` = ? OR pa.`user_id` = ?)
                   )";
            $params = [$userId, $userId, $userId];
        }

        $sql .= " GROUP BY s.`id`, s.`slug`, s.`title`, s.`owner_id`
                  ORDER BY s.`title` ASC, s.`id` ASC";

        $rows = Db::run($sql, $params)->fetchAll();

        $result = [];
        foreach ((array) $rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $title = trim((string) ($row['title'] ?? ''));
            $slug = trim((string) ($row['slug'] ?? ''));
            $result[] = [
                'id' => $id,
                'slug' => $slug,
                'title' => $title !== '' ? $title : $slug,
                'owner_id' => (int) ($row['owner_id'] ?? 0),
                'count' => (int) ($row['posts_count'] ?? 0),
            ];
        }

        return $result;
    }

    /** @return array{id:int,slug:string,title:string,owner_id:int}|null */
    public static function findById(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }

        $row = Db::run(
            "SELECT `id`, `slug`, `title`, `owner_id` FROM `" . self::TABLE . "` WHERE `id` = ? LIMIT 1",
            [$id]
        )->fetch();

        return is_array($row) ? self::normalize($row) : null;
    }

    /** @return array{id:int,slug:string,title:string,owner_id:int}|null */
    public static function findBySlug(string $slug): ?array
    {
        $slug = trim($slug);
        if ($slug === '') {
            return null;
        }

        $row = Db::run(
            "SELECT `id`, `slug`, `title`, `owner_id` FROM `" . self::TABLE . "` WHERE `slug` = ? LIMIT 1",
            [$slug]
        )->fetch();

        return is_array($row) ? self::normalize($row) : null;
    }

    /**
     * Серия записи и номер части в ней.
     *
     * @return array{id:int,slug:string,title:string,owner_id:int,position:int}|null
     */
    public static function forPost(int $postId): ?array
    {
        if ($postId < 1) {
            return null;
        }

        $row = Db::run(
            "SELECT s.`id`, s.`slug`, s.`title`, s.`owner_id`, ps.`position`
             FROM `" . self::LINK_TABLE . "` ps
             JOIN `" . self::TABLE . "` s ON s.`id` = ps.`series_id`
             WHERE ps.`entry_id` = ? LIMIT 1",
            [$postId]
        )->fetch();

        if (!is_array($row)) {
            return null;
        }

        $series = self::normalize($row);
        $series['position'] = max(1, (int) ($row['position'] ?? 1));

        return $series;
    }

    /**
     * Может ли пользователь управлять любыми сериями (администратор/редактор).
     *
     * @param array<string, mixed>|null $user
     */
    public static function canManageAll(int $userId, ?array $user = null): bool
    {
        $gate = ContainerFactory::getSingleton(Gate::class);

        return $userId > 0 && $gate instanceof Gate && $gate->allows($userId, 'content.edit', $user);
    }

    /**
     * @param array{id?:int,owner_id?:int} $series
     * @param array<string, mixed>|null $user
     */
    public static function canUseSeries(array $series, int $userId, ?array $user = null): bool
    {
        if ($userId < 1) {
            return false;
        }
        $seriesId = (int) ($series['id'] ?? 0);
        if ($seriesId < 1) {
            return false;
        }
        if ((int) ($series['owner_id'] ?? 0) === $userId) {
            return true;
        }
        if (self::canManageAll($userId, $user)) {
            return true;
        }

        return self::isParticipant($seriesId, $userId);
    }

    /** Участвует ли пользователь в серии как автор или соавтор записи. */
    public static function isParticipant(int $seriesId, int $userId): bool
    {
        if ($seriesId < 1 || $userId < 1) {
            return false;
        }

        return (bool) Db::run(
            "SELECT 1
             FROM `" . self::LINK_TABLE . "` ps
             JOIN `entries` p ON p.`id` = ps.`entry_id` AND p.`deleted_at` IS NULL
             LEFT JOIN `entry_authors` pa ON pa.`entry_id` = p.`id`
             WHERE ps.`series_id` = ?
               AND (p.`author_id` = ? OR pa.`user_id` = ?)
             LIMIT 1",
            [$seriesId, $userId, $userId]
        )->fetchColumn();
    }

    /**
     * Привязать запись к серии (по slug/title из формы) или создать новую.
     *
     * Пустой title убирает запись из серии. Для существующей серии название
     * и slug не меняются: это свойства серии, а не отдельной записи.
     *
     * @param array<string, mixed>|null $actor
     */
    public static function saveForPost(
        int $postId,
        int $actorId,
        ?array $actor,
        string $title,
        string $slugInput,
        int $order
    ): bool {
        if ($postId < 1 || $actorId < 1) {
            return false;
        }

        $title = trim($title);
        if ($title === '') {
            Db::run("DELETE FROM `" . self::LINK_TABLE . "` WHERE `entry_id` = ?", [$postId]);

            return true;
        }

        $slug = Entry::makeSlug(trim($slugInput) !== '' ? $slugInput : $title);
        if ($slug === '') {
            return false;
        }

        $existing = self::findBySlug($slug);
        if ($existing !== null) {
            if (!self::canUseSeries($existing, $actorId, $actor)) {
                return false;
            }
            $seriesId = (int) $existing['id'];
        } else {
            $ownerId = self::postAuthorId($postId);
            if ($ownerId < 1) {
                $ownerId = $actorId;
            }
            $allowed = $ownerId === $actorId
                || self::canManageAll($actorId, $actor)
                || self::isCoAuthor($postId, $actorId);
            if (!$allowed) {
                return false;
            }

            Db::run(
                "INSERT INTO `" . self::TABLE . "` (`slug`, `title`, `owner_id`, `created_at`, `updated_at`)
                 VALUES (?, ?, ?, NOW(), NOW())",
                [$slug, $title, $ownerId]
            );
            $created = self::findBySlug($slug);
            if ($created === null) {
                return false;
            }
            $seriesId = (int) $created['id'];
        }

        Db::run(
            "INSERT INTO `" . self::LINK_TABLE . "` (`entry_id`, `series_id`, `position`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                 `series_id` = VALUES(`series_id`),
                 `position` = VALUES(`position`),
                 `updated_at` = NOW()",
            [$postId, $seriesId, max(1, $order)]
        );

        return true;
    }

    /**
     * Опубликованные части серии по slug, в порядке номеров.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function parts(string $slug): array
    {
        $series = self::findBySlug($slug);
        if ($series === null) {
            return [];
        }

        // Серии собираются только из записей типа post.
        $rows = Db::run(
            "SELECT ps.`entry_id` AS `entry_id`, ps.`position`
             FROM `" . self::LINK_TABLE . "` ps
             JOIN `entries` p ON p.`id` = ps.`entry_id`
                 AND p.`deleted_at` IS NULL AND p.`type` = 'post'
             WHERE ps.`series_id` = ?",
            [$series['id']]
        )->fetchAll();

        $ids = [];
        $positions = [];
        foreach ((array) $rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $postId = (int) ($row['entry_id'] ?? 0);
            if ($postId < 1) {
                continue;
            }
            $ids[] = $postId;
            $positions[$postId] = max(1, (int) ($row['position'] ?? 1));
        }

        $entries = (new EntryQuery(Db::adapter()))->publishedByIds($ids);
        foreach ($entries as &$entry) {
            $entry['series_order'] = $positions[(int) ($entry['id'] ?? 0)] ?? 0;
        }
        unset($entry);

        usort($entries, static function (array $a, array $b): int {
            return [
                (int) ($a['series_order'] ?? 0),
                (string) ($a['published_at'] ?? ''),
                (int) ($a['id'] ?? 0),
            ] <=> [
                (int) ($b['series_order'] ?? 0),
                (string) ($b['published_at'] ?? ''),
                (int) ($b['id'] ?? 0),
            ];
        });

        return $entries;
    }

    private static function isCoAuthor(int $postId, int $userId): bool
    {
        return (new EntryAuthor(Db::adapter()))->isCoAuthor($postId, $userId);
    }

    /** Название серии по slug. */
    public static function title(string $slug): string
    {
        $series = self::findBySlug($slug);

        return $series !== null && $series['title'] !== '' ? $series['title'] : $slug;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id:int,slug:string,title:string,owner_id:int}
     */
    private static function normalize(array $row): array
    {
        $slug = trim((string) ($row['slug'] ?? ''));
        $title = trim((string) ($row['title'] ?? ''));

        return [
            'id' => (int) ($row['id'] ?? 0),
            'slug' => $slug,
            'title' => $title !== '' ? $title : $slug,
            'owner_id' => (int) ($row['owner_id'] ?? 0),
        ];
    }

    private static function postAuthorId(int $postId): int
    {
        $authorId = Db::run(
            "SELECT `author_id` FROM `entries` WHERE `id` = ? LIMIT 1",
            [$postId]
        )->fetchColumn();

        return (int) ($authorId ?: 0);
    }
}
