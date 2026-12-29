<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Исходящие и входящие webmention-уведомления между сайтами.
 *
 * Исходящая очередь в отдельной таблице (webmention_outbox): попытка
 * отправить не блокирует публикацию, а ответ проверяется после.
 */
final class Webmention
{
    private const TABLE = 'webmentions';
    private const OUTBOX = 'webmentions_outbox';

    private const COLUMNS = '`id`, `entry_id` AS `entry_id`, `source`, `target`, `type`, `author_name`, `author_url`, `content_text`, `status`, `ip_address`, `created_at`';

    private const COLUMNS_W = 'w.`id`, w.`entry_id` AS `entry_id`, w.`source`, w.`target`, w.`type`, w.`author_name`, w.`author_url`, w.`content_text`, w.`status`, w.`ip_address`, w.`created_at`';

    private const OUTBOX_COLUMNS = '`id`, `entry_id`, `source`, `target`, `endpoint`, `status`, `attempts`, `last_error`, `created_at`, `updated_at`, `locked_at`';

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

    /** Сколько минут держится аренда задачи. */
    private const OUTBOX_LEASE_MINUTES = 10;

    public function __construct(private readonly Database $db)
    {
    }

    /** Создать входящее упоминание. Возвращает id или null, если уже есть (unique).
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): ?int
    {
        $this->db->run(
            "INSERT INTO `" . self::TABLE . "`
             (`entry_id`, `source`, `target`, `type`, `author_name`, `author_url`,
              `content_text`, `status`, `ip_address`, `created_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE `id` = LAST_INSERT_ID(`id`)",
            [
                $data['entry_id'] ?? null,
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

        $id = $this->db->lastId();

        return $id > 0 ? $id : null;
    }

    /** Существует ли уже упоминание (source+target). */
    public function exists(string $source, string $target): bool
    {
        $row = $this->db->run(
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
    public function approvedForPost(int $postId): array
    {
        $rows = $this->db->run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "`
             WHERE `entry_id` = ? AND `status` = ?
             ORDER BY `created_at` ASC, `id` ASC",
            [$postId, self::STATUS_APPROVED]
        )->fetchAll();

        return (array) $rows;
    }

    /** Упоминания для админки с заголовком поста.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forAdmin(?string $status, int $limit = 50, int $offset = 0): array
    {
        $sql = "SELECT " . self::COLUMNS_W . ", p.`title` AS post_title, p.`slug` AS post_slug, p.`locale` AS post_locale
                FROM `" . self::TABLE . "` w
                LEFT JOIN `entries` p ON p.`id` = w.`entry_id`";
        $params = [];

        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $sql .= " WHERE w.`status` = ?";
            $params[] = $status;
        }

        $sql .= " ORDER BY w.`created_at` DESC, w.`id` DESC LIMIT ? OFFSET ?";
        $params[] = $limit;
        $params[] = $offset;

        return (array) $this->db->run($sql, $params)->fetchAll();
    }

    /** Счётчики по статусам.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $rows = $this->db->run(
            "SELECT `status`, COUNT(*) AS cnt FROM `" . self::TABLE . "` GROUP BY `status`"
        )->fetchAll();

        $out = [self::STATUS_PENDING => 0, self::STATUS_APPROVED => 0, self::STATUS_SPAM => 0, self::STATUS_REJECTED => 0];
        foreach ((array) $rows as $row) {
            $out[(string) $row['status']] = (int) $row['cnt'];
        }

        return $out;
    }

    public function countPending(): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "` WHERE `status` = ?",
            [self::STATUS_PENDING]
        )->fetchColumn();
    }

    /** Сменить статус входящего упоминания. */
    public function setStatus(int $id, string $status): bool
    {
        if (!in_array($status, self::STATUSES, true)) {
            return false;
        }

        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `status` = ? WHERE `id` = ?",
            [$status, $id]
        );

        return true;
    }

    public function delete(int $id): void
    {
        $this->db->run("DELETE FROM `" . self::TABLE . "` WHERE `id` = ?", [$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $row = $this->db->run("SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` WHERE `id` = ? LIMIT 1", [$id])->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    // --- Исходящие (очередь) ---

    /** Добавить задачу в очередь исходящих (игнорируя дубликаты source+target).
     *
     * `endpoint` = null означает «эндпоинт ещё не найден»: обнаружение
     * выполняется в фоне при разборе очереди, чтобы сохранение поста
     * не зависело от скорости чужих сайтов.
     */
    public function enqueueOutgoing(string $source, string $target, ?string $endpoint, ?int $entryId = null): void
    {
        $this->db->run(
            "INSERT IGNORE INTO `" . self::OUTBOX . "`
             (`entry_id`, `source`, `target`, `endpoint`, `status`, `created_at`)
             VALUES (?, ?, ?, ?, 'pending', NOW())",
            [$entryId !== null && $entryId > 0 ? $entryId : null, $source, $target, $endpoint]
        );
    }

    /** Задачи исходящих, готовые к отправке (свободные или с истёкшей арендой).
     *
     * @return array<int, array<string, mixed>>
     */
    public function outgoingPending(int $limit = 10): array
    {
        $rows = $this->db->run(
            "SELECT " . self::OUTBOX_COLUMNS . " FROM `" . self::OUTBOX . "`
             WHERE `status` = 'pending' AND `attempts` < 5
               AND (`locked_at` IS NULL OR `locked_at` < DATE_SUB(NOW(), INTERVAL ? MINUTE))
             ORDER BY `created_at` ASC
             LIMIT ?",
            [self::OUTBOX_LEASE_MINUTES, $limit]
        )->fetchAll();

        return (array) $rows;
    }

    /** Снять исходящую задачу с отправки (источник больше не опубликован). */
    public function cancelOutgoing(int $id): void
    {
        $this->db->run(
            "UPDATE `" . self::OUTBOX . "`
             SET `status` = 'cancelled', `locked_at` = NULL, `updated_at` = NOW()
             WHERE `id` = ?",
            [$id]
        );
    }

    /** Взять задачу в работу. false — её уже забрал другой обработчик. */
    public function lockOutgoing(int $id): bool
    {
        $statement = $this->db->run(
            "UPDATE `" . self::OUTBOX . "`
             SET `locked_at` = NOW()
             WHERE `id` = ? AND `status` = 'pending' AND `attempts` < 5
               AND (`locked_at` IS NULL OR `locked_at` < DATE_SUB(NOW(), INTERVAL ? MINUTE))",
            [$id, self::OUTBOX_LEASE_MINUTES]
        );

        return $statement->rowCount() > 0;
    }

    /** Сохранить найденный эндпоинт исходящей задачи. */
    public function setOutgoingEndpoint(int $id, string $endpoint): void
    {
        $this->db->run(
            "UPDATE `" . self::OUTBOX . "` SET `endpoint` = ?, `updated_at` = NOW() WHERE `id` = ?",
            [$endpoint, $id]
        );
    }

    /** Отметить исходящую задачу как доставленную/недоставленную. */
    public function markOutgoingSent(int $id, bool $ok, string $error = ''): void
    {
        if ($ok) {
            $this->db->run(
                "UPDATE `" . self::OUTBOX . "` SET `status` = 'sent', `locked_at` = NULL, `updated_at` = NOW() WHERE `id` = ?",
                [$id]
            );
        } else {
            $this->db->run(
                "UPDATE `" . self::OUTBOX . "`
                 SET `attempts` = `attempts` + 1, `last_error` = ?, `locked_at` = NULL, `updated_at` = NOW()
                 WHERE `id` = ?",
                [mb_substr($error, 0, 500), $id]
            );
        }
    }

    /** Число «застрявших» задач: исчерпаны попытки, но не отправлено. */
    public function outboxStuckCount(): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `" . self::OUTBOX . "` WHERE `status` = 'pending' AND `attempts` >= 5"
        )->fetchColumn();
    }

    /**
     * Почистить старые задачи очереди.
     *
     * Отправленные и исчерпавшие попытки удаляем через $days дней,
     * чтобы таблица не росла бесконечно при отключённом кроне.
     */
    public function purgeOutbox(int $days = 30): int
    {
        $statement = $this->db->run(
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
    public function outboxCounts(): array
    {
        $rows = $this->db->run(
            "SELECT `status`, COUNT(*) AS cnt FROM `" . self::OUTBOX . "` GROUP BY `status`"
        )->fetchAll();

        $out = ['pending' => 0, 'sent' => 0];
        foreach ((array) $rows as $row) {
            $out[(string) $row['status']] = (int) $row['cnt'];
        }

        return $out;
    }
}
