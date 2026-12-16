<?php

declare(strict_types=1);

namespace App\Models;

use Hleb\Base\Model;

/**
 * Webmention: входящие упоминания и очередь исходящих.
 *
 * Входящие статусы: pending (на модерации), approved (показан под постом),
 * spam, rejected.
 */
final class Webmention extends Model
{
    private const TABLE = 'webmentions';
    private const OUTBOX = 'webmentions_outbox';

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_SPAM = 'spam';
    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_SPAM,
        self::STATUS_REJECTED,
    ];

    public const TYPES = ['mention', 'reply', 'like', 'repost', 'rsvp', 'bookmark', 'like-of', 'repost-of'];

    /** Создать входящее упоминание. Возвращает id или null, если уже есть (unique).
     *
     * @param array<string, mixed> $data
     */
    public static function create(array $data): ?int
    {
        Db::run(
            "INSERT INTO `" . self::TABLE . "`
             (`post_id`, `source`, `target`, `type`, `author_name`, `author_url`,
              `content_text`, `status`, `ip_address`, `created_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE `id` = LAST_INSERT_ID(`id`)",
            [
                $data['post_id'] ?? null,
                $data['source'],
                $data['target'],
                $data['type'] ?? 'mention',
                $data['author_name'] ?? null,
                $data['author_url'] ?? null,
                $data['content_text'] ?? null,
                $data['status'] ?? self::STATUS_PENDING,
                $data['ip_address'] ?? null,
            ]
        );

        $id = (int) \Hleb\Static\DB::getPdoInstance()->lastInsertId();

        return $id > 0 ? $id : null;
    }

    /** Существует ли уже упоминание (source+target). */
    public static function exists(string $source, string $target): bool
    {
        $row = Db::run(
            "SELECT `id` FROM `" . self::TABLE . "`
             WHERE `source` = ? AND `target` = ? LIMIT 1",
            [$source, $target]
        )->fetch();

        return is_array($row) && $row !== [];
    }

    /** Одобренные упоминания поста — для блока «Обсуждение в вебе».
     *
     * @return array<int, array<string, mixed>>
     */
    public static function approvedForPost(int $postId): array
    {
        $rows = Db::run(
            "SELECT * FROM `" . self::TABLE . "`
             WHERE `post_id` = ? AND `status` = ?
             ORDER BY `created_at` ASC, `id` ASC",
            [$postId, self::STATUS_APPROVED]
        )->fetchAll();

        return (array) $rows;
    }

    /** Упоминания для админки с заголовком поста.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function forAdmin(?string $status, int $limit = 50, int $offset = 0): array
    {
        $sql = "SELECT w.*, p.`title` AS post_title, p.`slug` AS post_slug
                FROM `" . self::TABLE . "` w
                LEFT JOIN `posts` p ON p.`id` = w.`post_id`";
        $params = [];

        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $sql .= " WHERE w.`status` = ?";
            $params[] = $status;
        }

        $sql .= " ORDER BY w.`created_at` DESC, w.`id` DESC LIMIT ? OFFSET ?";
        $params[] = $limit;
        $params[] = $offset;

        return (array) Db::run($sql, $params)->fetchAll();
    }

    /** Счётчики по статусам.
     *
     * @return array<string, int>
     */
    public static function counts(): array
    {
        $rows = Db::run(
            "SELECT `status`, COUNT(*) AS cnt FROM `" . self::TABLE . "` GROUP BY `status`"
        )->fetchAll();

        $out = [self::STATUS_PENDING => 0, self::STATUS_APPROVED => 0, self::STATUS_SPAM => 0, self::STATUS_REJECTED => 0];
        foreach ((array) $rows as $row) {
            $out[(string) $row['status']] = (int) $row['cnt'];
        }

        return $out;
    }

    public static function countPending(): int
    {
        return (int) Db::run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "` WHERE `status` = ?",
            [self::STATUS_PENDING]
        )->fetchColumn();
    }

    /** Сменить статус входящего упоминания. */
    public static function setStatus(int $id, string $status): bool
    {
        if (!in_array($status, self::STATUSES, true)) {
            return false;
        }

        Db::run(
            "UPDATE `" . self::TABLE . "` SET `status` = ? WHERE `id` = ?",
            [$status, $id]
        );

        return true;
    }

    public static function delete(int $id): void
    {
        Db::run("DELETE FROM `" . self::TABLE . "` WHERE `id` = ?", [$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function find(int $id): ?array
    {
        $row = Db::run("SELECT * FROM `" . self::TABLE . "` WHERE `id` = ? LIMIT 1", [$id])->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    // --- Исходящие (очередь) ---

    /** Добавить задачу в очередь исходящих (игнорируя дубликаты source+target).
     *
     * `endpoint` = null означает «эндпоинт ещё не найден»: обнаружение
     * выполняется в фоне при разборе очереди, чтобы сохранение поста
     * не зависело от скорости чужих сайтов.
     */
    public static function enqueueOutgoing(string $source, string $target, ?string $endpoint): void
    {
        Db::run(
            "INSERT IGNORE INTO `" . self::OUTBOX . "`
             (`source`, `target`, `endpoint`, `status`, `created_at`)
             VALUES (?, ?, ?, 'pending', NOW())",
            [$source, $target, $endpoint]
        );
    }

    /** Сколько минут держится аренда задачи. */
    private const OUTBOX_LEASE_MINUTES = 10;

    /** Задачи исходящих, готовые к отправке (свободные или с истёкшей арендой).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function outgoingPending(int $limit = 10): array
    {
        $rows = Db::run(
            "SELECT * FROM `" . self::OUTBOX . "`
             WHERE `status` = 'pending' AND `attempts` < 5
               AND (`locked_at` IS NULL OR `locked_at` < DATE_SUB(NOW(), INTERVAL ? MINUTE))
             ORDER BY `created_at` ASC
             LIMIT ?",
            [self::OUTBOX_LEASE_MINUTES, $limit]
        )->fetchAll();

        return (array) $rows;
    }

    /** Снять исходящую задачу с отправки (источник больше не опубликован). */
    public static function cancelOutgoing(int $id): void
    {
        Db::run(
            "UPDATE `" . self::OUTBOX . "`
             SET `status` = 'cancelled', `locked_at` = NULL, `updated_at` = NOW()
             WHERE `id` = ?",
            [$id]
        );
    }

    /** Взять задачу в работу. false — её уже забрал другой обработчик. */
    public static function lockOutgoing(int $id): bool
    {
        $statement = Db::run(
            "UPDATE `" . self::OUTBOX . "`
             SET `locked_at` = NOW()
             WHERE `id` = ? AND `status` = 'pending' AND `attempts` < 5
               AND (`locked_at` IS NULL OR `locked_at` < DATE_SUB(NOW(), INTERVAL ? MINUTE))",
            [$id, self::OUTBOX_LEASE_MINUTES]
        );

        return $statement->rowCount() > 0;
    }

    /** Сохранить найденный эндпоинт исходящей задачи. */
    public static function setOutgoingEndpoint(int $id, string $endpoint): void
    {
        Db::run(
            "UPDATE `" . self::OUTBOX . "` SET `endpoint` = ?, `updated_at` = NOW() WHERE `id` = ?",
            [$endpoint, $id]
        );
    }

    /** Отметить исходящую задачу как доставленную/недоставленную. */
    public static function markOutgoingSent(int $id, bool $ok, string $error = ''): void
    {
        if ($ok) {
            Db::run(
                "UPDATE `" . self::OUTBOX . "` SET `status` = 'sent', `locked_at` = NULL, `updated_at` = NOW() WHERE `id` = ?",
                [$id]
            );
        } else {
            Db::run(
                "UPDATE `" . self::OUTBOX . "`
                 SET `attempts` = `attempts` + 1, `last_error` = ?, `locked_at` = NULL, `updated_at` = NOW()
                 WHERE `id` = ?",
                [mb_substr($error, 0, 500), $id]
            );
        }
    }

    /** Число «застрявших» задач: исчерпаны попытки, но не отправлено. */
    public static function outboxStuckCount(): int
    {
        return (int) Db::run(
            "SELECT COUNT(*) FROM `" . self::OUTBOX . "` WHERE `status` = 'pending' AND `attempts` >= 5"
        )->fetchColumn();
    }

    /**
     * Почистить старые задачи очереди.
     *
     * Отправленные и исчерпавшие попытки удаляем через $days дней,
     * чтобы таблица не росла бесконечно при отключённом кроне.
     */
    public static function purgeOutbox(int $days = 30): int
    {
        $statement = Db::run(
            "DELETE FROM `" . self::OUTBOX . "`
             WHERE (`status` = 'sent' OR `attempts` >= 5)
               AND `updated_at` < DATE_SUB(NOW(), INTERVAL ? DAY)",
            [$days]
        );

        return $statement->rowCount();
    }

    /** Счётчики очереди исходящих для страницы состояния.
     *
     * @return array<string, int>
     */
    public static function outboxCounts(): array
    {
        $rows = Db::run(
            "SELECT `status`, COUNT(*) AS cnt FROM `" . self::OUTBOX . "` GROUP BY `status`"
        )->fetchAll();

        $out = ['pending' => 0, 'sent' => 0];
        foreach ((array) $rows as $row) {
            $out[(string) $row['status']] = (int) $row['cnt'];
        }

        return $out;
    }
}
