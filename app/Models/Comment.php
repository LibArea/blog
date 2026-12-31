<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;
use App\Services\Pagination\Paginator;

/**
 * Комментарии к постам.
 *
 * Статусы: pending (на модерации), approved (опубликован), spam.
 * Поддерживается вложенность через parent_id.
 */
final class Comment
{
    private const TABLE = 'comments';

    private const COLUMNS = '`id`, `entry_id` AS `entry_id`, `parent_id`, `user_id`, `author_name`, `author_email`, `content`, `status`, `is_best`, `ip_address`, `user_agent`, `created_at`, `updated_at`, `deleted_at`, `edited_at`';

    private const COLUMNS_C = 'c.`id`, c.`entry_id` AS `entry_id`, c.`parent_id`, c.`user_id`, c.`author_name`, c.`author_email`, c.`content`, c.`status`, c.`is_best`, c.`ip_address`, c.`user_agent`, c.`created_at`, c.`updated_at`, c.`deleted_at`, c.`edited_at`';

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_SPAM = 'spam';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_SPAM];

    /** Предельная длина текста комментария. */
    public const MAX_LENGTH = 5000;

    public function __construct(
        private readonly Database $db,
        private readonly ?Reaction $reaction = null,
    ) {
    }

    /**
     * Одобренные комментарии поста (плоский список, по времени).
     *
     * @return array<int, array<string, mixed>>
     */
    public function approvedForPost(int $postId): array
    {
        $rows = $this->db->run(
            "SELECT " . self::COLUMNS_C . ", u.username AS user_name, av.`path` AS avatar_path
             FROM `" . self::TABLE . "` c
             LEFT JOIN `users` u ON u.`id` = c.`user_id`
             LEFT JOIN `media` av ON av.`id` = u.`avatar_id`
             WHERE c.`entry_id` = ? AND c.`status` = ? AND c.`deleted_at` IS NULL
             ORDER BY c.`created_at` ASC, c.`id` ASC",
            [$postId, self::STATUS_APPROVED]
        )->fetchAll();

        return (array) $rows;
    }

    /**
     * Условия публичной опубликованной записи для списков комментариев.
     *
     * Типы берутся из реестра (комментарии включены, тип сейчас публичен),
     * а не только `post`: комментарии к вопросам видны наравне со статьями.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function approvedPostSql(): array
    {
        $types = array_values(array_intersect(
            \App\Services\Content\EntryTypes::commentableTypes(),
            array_keys(\App\Services\Content\EntryTypes::publicTypes())
        ));

        if ($types === []) {
            return ['1 = 0', []];
        }

        $placeholders = implode(', ', array_fill(0, count($types), '?'));

        return [
            "p.`deleted_at` IS NULL
               AND p.`type` IN ({$placeholders})
               AND p.`status` = 'published'
               AND p.`visibility` = '" . \App\Services\Content\EntryAccess::PUBLIC . "'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()",
            $types,
        ];
    }

    /**
     * Добавить к строкам комментариев готовый адрес записи с учётом её типа.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function withPostLinks(array $rows): array
    {
        foreach ($rows as &$row) {
            $slug = trim((string) ($row['post_slug'] ?? ''));
            $type = (string) ($row['post_type'] ?? 'post');
            $locale = isset($row['post_locale']) && (string) $row['post_locale'] !== '' ? (string) $row['post_locale'] : null;
            $row['post_url'] = $slug !== ''
                ? \App\Services\Content\EntryTypes::url($type, $slug, $locale)
                : '';
        }
        unset($row);

        return $rows;
    }

    /**
     * Последние одобренные комментарии с данными поста и автора — для сайдбара.
     *
     * @return array<int, array<string, mixed>>
     */
    public function latestApproved(int $limit = 10): array
    {
        $limit = Paginator::clampLimit($limit, 10, 50);
        [$postSql, $typeParams] = self::approvedPostSql();

        $rows = $this->db->run(
            "SELECT c.`id`, c.`content`, c.`created_at`,
                    u.`username` AS user_name,
                    p.`slug` AS post_slug, p.`title` AS post_title,
                    p.`type` AS post_type, p.`locale` AS post_locale
             FROM `" . self::TABLE . "` c
             LEFT JOIN `users` u ON u.`id` = c.`user_id`
             LEFT JOIN `entries` p ON p.`id` = c.`entry_id`
             WHERE c.`status` = ?
               AND c.`deleted_at` IS NULL
               AND " . $postSql . "
             ORDER BY c.`created_at` DESC, c.`id` DESC
             LIMIT ?",
            [self::STATUS_APPROVED, ...$typeParams, $limit]
        )->fetchAll();

        $rows = $this->withPostLinks((array) $rows);

        // Короткое превью по границе слова: убираем разметку и лишние пробелы,
        // берём N слов и добавляем многоточие, если текст обрезан.
        foreach ($rows as &$row) {
            $row['preview'] = $this->previewWords((string) ($row['content'] ?? ''), 8);
        }
        unset($row);

        return $rows;
    }

    /** Короткий текст без разметки: первые N слов, с многоточием при обрезке. */
    private function previewWords(string $text, int $words): string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', strip_tags($text)) ?? '');

        if ($clean === '') {
            return '';
        }

        $parts = preg_split('/\s+/u', $clean);
        if ($parts === false) {
            return '';
        }

        if (count($parts) <= $words) {
            return $clean;
        }

        return implode(' ', array_slice($parts, 0, $words)) . '…';
    }

    /**
     * Построить дерево из плоского списка комментариев (по parent_id).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>> корневые узлы с вложенным ключом children
     */
    public function tree(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $byId = [];
        $childrenOf = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $byId[$id] = $row;
            $childrenOf[$id] = [];
        }

        $roots = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $pid = $row['parent_id'] !== null ? (int) $row['parent_id'] : 0;
            if ($pid !== 0 && isset($byId[$pid])) {
                $childrenOf[$pid][] = $id;
            } else {
                $roots[] = $id;
            }
        }

        $build = static function (int $id) use (&$build, $childrenOf, $byId): array {
            $node = $byId[$id];
            $node['children'] = array_map($build, $childrenOf[$id]);

            return $node;
        };

        return array_map($build, $roots);
    }

    /** Корневой комментарий ветки, к которой относится комментарий. */
    public function rootId(int $id): int
    {
        if ($id < 1) {
            return 0;
        }

        $current = $id;
        $last = $id;
        $seen = [];

        while (!isset($seen[$current])) {
            $seen[$current] = true;
            $row = $this->db->run(
                "SELECT `id`, `parent_id`, `status`, `deleted_at` FROM `" . self::TABLE . "` WHERE `id` = ? LIMIT 1",
                [$current]
            )->fetch();

            if (!is_array($row) || $row === [] || !empty($row['deleted_at'])
                || (string) ($row['status'] ?? '') !== self::STATUS_APPROVED) {
                return $last;
            }

            $last = $current;
            $parent = (int) ($row['parent_id'] ?? 0);
            if ($parent <= 0) {
                return $current;
            }
            $current = $parent;
        }

        return $last;
    }

    /**
     * Корни веток для набора уже загруженных комментариев: id => id корня.
     *
     * @param array<int, array<string, mixed>> $comments
     * @return array<int, int>
     */
    public function rootIdsFor(array $comments): array
    {
        $parents = [];
        $ids = [];
        foreach ($comments as $comment) {
            $id = (int) ($comment['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
                $status = $comment['status'] ?? null;
                if (empty($comment['deleted_at'])
                    && ($status === null || (string) $status === self::STATUS_APPROVED)) {
                    $parents[$id] = (int) ($comment['parent_id'] ?? 0);
                }
            }
        }

        $roots = [];
        foreach ($ids as $id) {
            $current = $id;
            $seen = [];
            while (!isset($seen[$current])) {
                $seen[$current] = true;
                if (!isset($parents[$current])) {
                    break;
                }
                $parent = $parents[$current];
                if ($parent <= 0 || !isset($parents[$parent])) {
                    break;
                }
                $current = $parent;
            }
            $roots[$id] = $current;
        }

        return $roots;
    }

    /**
     * Найти комментарий по id.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $row = $this->db->run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` WHERE `id` = ? LIMIT 1",
            [$id]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Глубина комментария: у корневого — 1, у ответа — на единицу больше.
     *
     * Один рекурсивный запрос вместо запроса на каждый уровень.
     */
    public function depth(int $id): int
    {
        $depth = (int) $this->db->run(
            "WITH RECURSIVE `chain` AS (
                SELECT `id`, `parent_id`, 1 AS `depth` FROM `" . self::TABLE . "` WHERE `id` = ?
                UNION ALL
                SELECT c.`id`, c.`parent_id`, `chain`.`depth` + 1
                FROM `" . self::TABLE . "` c
                JOIN `chain` ON c.`id` = `chain`.`parent_id`
                WHERE `chain`.`depth` < 100
            )
            SELECT MAX(`depth`) FROM `chain`",
            [$id]
        )->fetchColumn();

        return max(1, $depth);
    }

    /**
     * Предок комментария на нужной глубине (или null, если такой нет).
     */
    public function ancestorAtDepth(int $id, int $targetDepth): ?int
    {
        if ($targetDepth < 1) {
            return null;
        }

        $found = $this->db->run(
            "WITH RECURSIVE `chain` AS (
                SELECT `id`, `parent_id`, 1 AS `depth` FROM `" . self::TABLE . "` WHERE `id` = ?
                UNION ALL
                SELECT c.`id`, c.`parent_id`, `chain`.`depth` + 1
                FROM `" . self::TABLE . "` c
                JOIN `chain` ON c.`id` = `chain`.`parent_id`
                WHERE `chain`.`depth` < 100
            )
            SELECT `id` FROM `chain` WHERE `depth` = ? LIMIT 1",
            [$id, $targetDepth]
        )->fetchColumn();

        return $found === false || $found === null ? null : (int) $found;
    }

    /**
     * Создать комментарий, возвращает id.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $this->db->run(
            "INSERT INTO `" . self::TABLE . "`
             (`entry_id`, `parent_id`, `user_id`, `author_name`, `author_email`,
              `content`, `status`, `ip_address`, `user_agent`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(?, NOW()), COALESCE(?, NOW()))",
            [
                $data['entry_id'],
                $data['parent_id'] ?? null,
                $data['user_id'] ?? null,
                $data['author_name'] ?? null,
                $data['author_email'] ?? null,
                $data['content'],
                $data['status'] ?? self::STATUS_PENDING,
                $data['ip_address'] ?? null,
                $data['user_agent'] ?? null,
                $data['created_at'] ?? null,
                $data['updated_at'] ?? null,
            ]
        );

        return $this->db->lastId();
    }

    /**
     * Комментарии для админки (с заголовком поста), опционально по статусу.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forAdmin(?string $status, int $limit = 50, int $offset = 0): array
    {
        $limit = Paginator::clampLimit($limit, 50);

        $sql = "SELECT " . self::COLUMNS_C . ", p.`title` AS post_title, p.`slug` AS post_slug,
                       p.`type` AS post_type, p.`locale` AS post_locale,
                       u.`username` AS user_name
                FROM `" . self::TABLE . "` c
                LEFT JOIN `entries` p ON p.`id` = c.`entry_id`
                LEFT JOIN `users` u ON u.`id` = c.`user_id`";
        $params = [];

        $sql .= " WHERE c.`deleted_at` IS NULL";

        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $sql .= " AND c.`status` = ?";
            $params[] = $status;
        }

        $sql .= " ORDER BY c.`created_at` DESC, c.`id` DESC LIMIT ? OFFSET ?";
        $params[] = $limit;
        $params[] = $offset;

        $rows = $this->db->run($sql, $params)->fetchAll();

        return $this->withPostLinks((array) $rows);
    }

    /**
     * Счётчики по статусам (для бейджей в админке).
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $rows = $this->db->run(
            "SELECT `status`, COUNT(*) AS cnt FROM `" . self::TABLE . "` WHERE `deleted_at` IS NULL GROUP BY `status`"
        )->fetchAll();

        $out = [self::STATUS_PENDING => 0, self::STATUS_APPROVED => 0, self::STATUS_SPAM => 0];
        foreach ((array) $rows as $row) {
            $out[(string) $row['status']] = (int) $row['cnt'];
        }

        return $out;
    }

    public function countPending(): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "` WHERE `status` = ? AND `deleted_at` IS NULL",
            [self::STATUS_PENDING]
        )->fetchColumn();
    }

    /**
     * Комментарии по дням (для графика активности дашборда).
     *
     * @return array<string, int> дата (Y-m-d) => число комментариев
     */
    public function countsByDay(string $from): array
    {
        $rows = $this->db->run(
            'SELECT DATE(`created_at`) AS `d`, COUNT(*) AS `c`
             FROM `' . self::TABLE . '`
             WHERE `deleted_at` IS NULL AND `created_at` >= ?
             GROUP BY DATE(`created_at`)',
            [$from . ' 00:00:00']
        )->fetchAll();

        $result = [];
        foreach ((array) $rows as $row) {
            $result[(string) $row['d']] = (int) $row['c'];
        }

        return $result;
    }

    /** Сменить статус комментария. */
    public function setStatus(int $id, string $status): bool
    {
        if (!in_array($status, self::STATUSES, true)) {
            return false;
        }

        $statement = $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `status` = ?, `updated_at` = NOW() WHERE `id` = ? AND `status` <> ?",
            [$status, $id, $status]
        );

        return $statement->rowCount() > 0;
    }

    /**
     * Удалить комментарий — мягко: строка остаётся с отметкой `deleted_at`.
     * Ответы других авторов не трогаем: они становятся корневыми в дереве.
     */
    public function delete(int $id): void
    {
        ($this->reaction ?? new Reaction($this->db))->clearFor('comment', $id);

        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `deleted_at` = NOW(), `updated_at` = NOW()
             WHERE `id` = ? AND `deleted_at` IS NULL",
            [$id]
        );
    }

    /** Изменить текст комментария. */
    public function update(int $id, string $content): bool
    {
        $content = mb_substr(trim($content), 0, self::MAX_LENGTH);

        if ($id <= 0 || $content === '') {
            return false;
        }

        $this->db->run(
            "UPDATE `" . self::TABLE . "`
             SET `content` = ?, `edited_at` = NOW(), `updated_at` = NOW()
             WHERE `id` = ? AND `deleted_at` IS NULL",
            [$content, $id]
        );

        return true;
    }

    /**
     * Комментарии пользователя с заголовком записи и числом ответов.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forUser(int $userId, int $limit = 20, int $offset = 0): array
    {
        $limit = Paginator::clampLimit($limit, 20);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run(
            "SELECT " . self::COLUMNS_C . ", p.`title` AS post_title, p.`slug` AS post_slug,
                    p.`type` AS post_type, p.`locale` AS post_locale,
                    (SELECT COUNT(*) FROM `" . self::TABLE . "` r
                     WHERE r.`parent_id` = c.`id` AND r.`deleted_at` IS NULL) AS replies_count
             FROM `" . self::TABLE . "` c
             LEFT JOIN `entries` p ON p.`id` = c.`entry_id`
             WHERE c.`user_id` = ? AND c.`deleted_at` IS NULL
             ORDER BY c.`created_at` DESC, c.`id` DESC
             LIMIT ? OFFSET ?",
            [$userId, $limit, $offset]
        )->fetchAll();

        return $this->withPostLinks($rows);
    }

    /** Сколько комментариев написал пользователь. */
    public function countForUser(int $userId): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "` WHERE `user_id` = ? AND `deleted_at` IS NULL",
            [$userId]
        )->fetchColumn();
    }

    /**
     * Одобренные комментарии пользователя — для публичной страницы автора.
     * Показываем только `approved`, как опубликованные посты.
     *
     * @return array<int, array<string, mixed>>
     */
    public function approvedForUser(int $userId, int $limit = 20, int $offset = 0): array
    {
        $limit = Paginator::clampLimit($limit, 20);

        [$postSql, $typeParams] = self::approvedPostSql();
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run(
            "SELECT " . self::COLUMNS_C . ", p.`title` AS post_title, p.`slug` AS post_slug,
                    p.`type` AS post_type, p.`locale` AS post_locale,
                    (SELECT COUNT(*) FROM `" . self::TABLE . "` r
                     WHERE r.`parent_id` = c.`id` AND r.`deleted_at` IS NULL) AS replies_count
             FROM `" . self::TABLE . "` c
             LEFT JOIN `entries` p ON p.`id` = c.`entry_id`
             WHERE c.`user_id` = ? AND c.`status` = ? AND c.`deleted_at` IS NULL
               AND " . $postSql . "
             ORDER BY c.`created_at` DESC, c.`id` DESC
             LIMIT ? OFFSET ?",
            [$userId, self::STATUS_APPROVED, ...$typeParams, $limit, $offset]
        )->fetchAll();

        return $this->withPostLinks($rows);
    }

    /** Сколько одобренных комментариев написал пользователь. */
    public function countApprovedForUser(int $userId): int
    {
        [$postSql, $typeParams] = self::approvedPostSql();

        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "` c
             LEFT JOIN `entries` p ON p.`id` = c.`entry_id`
             WHERE c.`user_id` = ? AND c.`status` = ? AND c.`deleted_at` IS NULL
               AND " . $postSql,
            [$userId, self::STATUS_APPROVED, ...$typeParams]
        )->fetchColumn();
    }

    /**
     * Число одобренных комментариев для списка постов — для карточек.
     *
     * @param array<int> $postIds
     * @return array<int, int> entry_id => count
     */
    public function countApprovedForPosts(array $postIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $postIds))));
        if ($ids === []) {
            return [];
        }

        $in = implode(',', $ids);
        $rows = $this->db->run(
            "SELECT `entry_id` AS `entry_id`, COUNT(*) AS `cnt`
             FROM `" . self::TABLE . "`
             WHERE `entry_id` IN ($in) AND `status` = ? AND `deleted_at` IS NULL
             GROUP BY `entry_id`",
            [self::STATUS_APPROVED]
        )->fetchAll();

        $map = [];
        foreach ((array) $rows as $r) {
            $map[(int) $r['entry_id']] = (int) $r['cnt'];
        }

        return $map;
    }

    /**
     * Записи, у которых есть одобренный лучший ответ.
     *
     * @param array<int> $postIds
     * @return array<int, true> entry_id => true
     */
    public function bestForPosts(array $postIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $postIds))));
        if ($ids === []) {
            return [];
        }

        $in = implode(',', $ids);
        $rows = $this->db->run(
            "SELECT DISTINCT `entry_id` AS `entry_id` FROM `" . self::TABLE . "`
             WHERE `entry_id` IN ($in) AND `is_best` = 1 AND `status` = ? AND `deleted_at` IS NULL",
            [self::STATUS_APPROVED]
        )->fetchAll();

        $map = [];
        foreach ((array) $rows as $row) {
            $map[(int) $row['entry_id']] = true;
        }

        return $map;
    }

    /**
     * Удалённые комментарии (мягко) для отдельной вкладки админки.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forAdminDeleted(int $limit = 50, int $offset = 0): array
    {
        $limit = Paginator::clampLimit($limit, 50);

        $rows = $this->db->run(
            "SELECT " . self::COLUMNS_C . ", p.`title` AS post_title, p.`slug` AS post_slug,
                    p.`type` AS post_type, p.`locale` AS post_locale,
                    u.`username` AS user_name
             FROM `" . self::TABLE . "` c
             LEFT JOIN `entries` p ON p.`id` = c.`entry_id`
             LEFT JOIN `users` u ON u.`id` = c.`user_id`
             WHERE c.`deleted_at` IS NOT NULL
             ORDER BY c.`deleted_at` DESC, c.`id` DESC
             LIMIT ? OFFSET ?",
            [$limit, $offset]
        )->fetchAll();

        return $this->withPostLinks((array) $rows);
    }

    /** Сколько комментариев в корзине. */
    public function countDeleted(): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "` WHERE `deleted_at` IS NOT NULL"
        )->fetchColumn();
    }

    /** Вернуть удалённый комментарий. */
    public function restore(int $id): bool
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `deleted_at` = NULL, `updated_at` = NOW()
             WHERE `id` = ? AND `deleted_at` IS NOT NULL",
            [$id]
        );

        return true;
    }

    /** Есть ли ответы на комментарий. */
    public function hasReplies(int $id): bool
    {
        $row = $this->db->run(
            "SELECT `id` FROM `" . self::TABLE . "` WHERE `parent_id` = ? AND `deleted_at` IS NULL LIMIT 1",
            [$id]
        )->fetch();

        return is_array($row) && $row !== [];
    }

    /** @return array<string, mixed>|null Свой комментарий по id. */
    public function findOwned(int $id, int $userId): ?array
    {
        $row = $this->db->run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` WHERE `id` = ? AND `user_id` = ? AND `deleted_at` IS NULL LIMIT 1",
            [$id, $userId]
        )->fetch();

        return $row === false ? null : $row;
    }

    /** Количество комментариев поста (одобренных). */
    public function countApproved(int $postId): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "` WHERE `entry_id` = ? AND `status` = ? AND `deleted_at` IS NULL",
            [$postId, self::STATUS_APPROVED]
        )->fetchColumn();
    }

    /**
     * Отметить комментарий лучшим ответом записи.
     *
     * Прежняя отметка у этой записи снимается в той же транзакции.
     */
    public function setBest(int $postId, int $commentId): bool
    {
        if ($postId <= 0 || $commentId <= 0) {
            return false;
        }

        return (bool) $this->db->transaction(function () use ($postId, $commentId): bool {
            $row = $this->db->run(
                "SELECT `id` FROM `" . self::TABLE . "`
                 WHERE `id` = ? AND `entry_id` = ? AND `status` = ? AND `deleted_at` IS NULL LIMIT 1",
                [$commentId, $postId, self::STATUS_APPROVED]
            )->fetch();

            if (!is_array($row) || $row === []) {
                return false;
            }

            $this->db->run(
                "UPDATE `" . self::TABLE . "` SET `is_best` = 0, `updated_at` = NOW()
                 WHERE `entry_id` = ? AND `is_best` <> 0",
                [$postId]
            );
            $this->db->run(
                "UPDATE `" . self::TABLE . "` SET `is_best` = 1, `updated_at` = NOW()
                 WHERE `id` = ? AND `entry_id` = ?",
                [$commentId, $postId]
            );

            return true;
        });
    }

    /** Снять отметку лучшего ответа у записи. */
    public function clearBest(int $postId): void
    {
        if ($postId <= 0) {
            return;
        }

        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `is_best` = 0, `updated_at` = NOW()
             WHERE `entry_id` = ? AND `is_best` <> 0",
            [$postId]
        );
    }

    /** Привязать комментарий к родителю (для импорта, когда id уже известны). */
    public function setParent(int $id, int $parentId): void
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `parent_id` = ? WHERE `id` = ?",
            [$parentId, $id]
        );
    }

    /**
     * Создать комментарий при импорте (даты и deleted_at из архива). Возвращает id.
     *
     * @param array<string, mixed> $data
     */
    public function importCreate(array $data): int
    {
        $this->db->run(
            "INSERT INTO `" . self::TABLE . "` (`entry_id`, `parent_id`, `user_id`, `author_name`, `author_email`,
                `content`, `status`, `created_at`, `updated_at`, `edited_at`, `deleted_at`)
             VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $data['entry_id'],
                $data['user_id'] ?? null,
                $data['author_name'] ?? null,
                $data['author_email'] ?? null,
                $data['content'],
                $data['status'] ?? self::STATUS_APPROVED,
                $data['created_at'] ?? date('Y-m-d H:i:s'),
                $data['updated_at'] ?? date('Y-m-d H:i:s'),
                $data['edited_at'] ?? null,
                $data['deleted_at'] ?? null,
            ]
        );

        return $this->db->lastId();
    }

    /**
     * Все комментарии с полями экспорта, в исходном порядке.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allForExport(): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run(
            "SELECT `id`, `entry_id` AS `entry_id`, `parent_id`, `user_id`, `author_name`, `author_email`, `content`,
                    `status`, `is_best`, `created_at`, `updated_at`, `edited_at`, `deleted_at`
             FROM `" . self::TABLE . "` ORDER BY `id` ASC"
        )->fetchAll();

        return $rows;
    }
}
