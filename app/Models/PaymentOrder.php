<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Заказы: донат, покупка записи, будущие подписки.
 *
 * Сумма и название фиксируются в заказе на момент оформления, чтобы
 * последующее изменение цены записи не меняло уже созданные заказы.
 */
final class PaymentOrder
{
    public const TABLE = 'payment_orders';

    public const KIND_DONATION = 'donation';

    public const KIND_POST = 'post';

    /** Получатель-автор записи для донат-заказа. */
    public const RESOURCE_AUTHOR = 'author';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REFUNDED = 'refunded';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PAID,
        self::STATUS_CANCELLED,
        self::STATUS_REFUNDED,
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array{
     *     user_id?: int|null,
     *     email?: string|null,
     *     kind: string,
     *     resource_type?: string|null,
     *     resource_id?: int|null,
     *     title: string,
     *     amount: int,
     *     currency: string,
     *     provider?: string|null
     * } $data
     */
    public function create(array $data): int
    {
        $this->db->run(
            "INSERT INTO `" . self::TABLE . "`
                (`user_id`, `email`, `kind`, `resource_type`, `resource_id`,
                 `title`, `amount`, `currency`, `status`, `provider`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())",
            [
                $data['user_id'] ?? null,
                $data['email'] ?? null,
                $data['kind'],
                $data['resource_type'] ?? null,
                $data['resource_id'] ?? null,
                $data['title'],
                $data['amount'],
                $data['currency'],
                self::STATUS_PENDING,
                $data['provider'] ?? null,
            ]
        );

        return $this->db->lastId();
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }

        $row = $this->db->run(
            "SELECT o.`id`, o.`user_id`, o.`email`, o.`kind`, o.`resource_type`, o.`resource_id`,
                    o.`title`, o.`amount`, o.`currency`, o.`status`, o.`provider`,
                    o.`created_at`, o.`updated_at`, o.`paid_at`, o.`cancelled_at`,
                    u.`username`, u.`email` AS `user_email`
             FROM `" . self::TABLE . "` o
             LEFT JOIN `users` u ON u.`id` = o.`user_id`
             WHERE o.`id` = ?
             LIMIT 1",
            [$id]
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Заказ с блокировкой строки на время транзакции (SELECT ... FOR UPDATE).
     *
     * @return array<string, mixed>|null
     */
    public function lockById(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }

        $row = $this->db->run(
            "SELECT `id`, `user_id`, `email`, `kind`, `resource_type`, `resource_id`,
                    `title`, `amount`, `currency`, `status`, `provider`,
                    `created_at`, `updated_at`, `paid_at`, `cancelled_at`
             FROM `" . self::TABLE . "`
             WHERE `id` = ?
             LIMIT 1 FOR UPDATE",
            [$id]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Незавершённый заказ на покупку конкретной записи для пользователя.
     *
     * @return array<string, mixed>|null
     */
    public function findPendingPostOrder(int $userId, int $resourceId): ?array
    {
        if ($userId < 1 || $resourceId < 1) {
            return null;
        }

        $row = $this->db->run(
            "SELECT `id`, `user_id`, `kind`, `resource_type`, `resource_id`, `title`,
                    `amount`, `currency`, `status`, `provider`, `created_at`, `updated_at`
             FROM `" . self::TABLE . "`
             WHERE `user_id` = ? AND `kind` = ? AND `resource_type` = ? AND `resource_id` = ? AND `status` = ?
             ORDER BY `id` ASC
             LIMIT 1",
            [$userId, self::KIND_POST, AccessGrant::RESOURCE_POST, $resourceId, self::STATUS_PENDING]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    public function setProvider(int $id, string $provider): void
    {
        if ($id < 1 || $provider === '') {
            return;
        }

        $this->db->run(
            "UPDATE `" . self::TABLE . "`
             SET `provider` = ?, `updated_at` = NOW()
             WHERE `id` = ?",
            [$provider, $id]
        );
    }

    public function markPaid(int $id, ?string $provider = null): bool
    {
        if ($id < 1) {
            return false;
        }

        $statement = $this->db->run(
            "UPDATE `" . self::TABLE . "`
             SET `status` = ?, `provider` = COALESCE(?, `provider`),
                 `paid_at` = NOW(), `updated_at` = NOW()
             WHERE `id` = ? AND `status` IN (?, ?)",
            [self::STATUS_PAID, $provider, $id, self::STATUS_PENDING, self::STATUS_CANCELLED]
        );

        return $statement->rowCount() > 0;
    }

    /** Атомарный именованный lock MySQL для сериализации оформления заказа. */
    public function acquireNamedLock(string $name, int $timeoutSeconds = 10): bool
    {
        $row = $this->db->run(
            'SELECT GET_LOCK(?, ?) AS `locked`',
            [$name, max(0, $timeoutSeconds)]
        )->fetch();

        return is_array($row) && (int) ($row['locked'] ?? 0) === 1;
    }

    public function releaseNamedLock(string $name): void
    {
        try {
            $this->db->run('SELECT RELEASE_LOCK(?)', [$name])->fetch();
        } catch (\Throwable) {
            // соединение могло закрыться — блокировка снимется автоматически
        }
    }

    public function markCancelled(int $id): bool
    {
        if ($id < 1) {
            return false;
        }

        $statement = $this->db->run(
            "UPDATE `" . self::TABLE . "`
             SET `status` = ?, `cancelled_at` = NOW(), `updated_at` = NOW()
             WHERE `id` = ? AND `status` = ?",
            [self::STATUS_CANCELLED, $id, self::STATUS_PENDING]
        );

        return $statement->rowCount() > 0;
    }

    public function markRefunded(int $id): bool
    {
        if ($id < 1) {
            return false;
        }

        $statement = $this->db->run(
            "UPDATE `" . self::TABLE . "`
             SET `status` = ?, `updated_at` = NOW()
             WHERE `id` = ? AND `status` = ?",
            [self::STATUS_REFUNDED, $id, self::STATUS_PAID]
        );

        return $statement->rowCount() > 0;
    }

    /**
     * Список заказов для админки вместе с общим числом под фильтром.
     *
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public function adminPage(string $search = '', string $status = '', int $limit = 30, int $offset = 0): array
    {
        $where = ['1 = 1'];
        $params = [];

        $search = trim($search);
        if ($search !== '') {
            $like = '%' . self::escapeLike($search) . '%';
            $parts = [
                'o.`title` LIKE ? ESCAPE \'\\\\\'',
                'o.`email` LIKE ? ESCAPE \'\\\\\'',
                'u.`username` LIKE ? ESCAPE \'\\\\\'',
                'u.`email` LIKE ? ESCAPE \'\\\\\'',
            ];
            $params = [$like, $like, $like, $like];
            if (ctype_digit($search)) {
                $parts[] = 'o.`id` = ?';
                $params[] = (int) $search;
            }
            $where[] = '(' . implode(' OR ', $parts) . ')';
        }

        if (in_array($status, self::STATUSES, true)) {
            $where[] = 'o.`status` = ?';
            $params[] = $status;
        }

        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $sql = "SELECT o.`id`, o.`user_id`, o.`email`, o.`kind`, o.`resource_type`, o.`resource_id`,
                       o.`title`, o.`amount`, o.`currency`, o.`status`, o.`provider`,
                       o.`created_at`, o.`paid_at`,
                       u.`username`, u.`email` AS `user_email`,
                       COUNT(*) OVER () AS `total`
                FROM `" . self::TABLE . "` o
                LEFT JOIN `users` u ON u.`id` = o.`user_id`
                WHERE " . implode(' AND ', $where) . "
                ORDER BY o.`id` DESC
                LIMIT ? OFFSET ?";

        $rows = $this->db->run($sql, array_merge($params, [$limit, $offset]))->fetchAll();
        $total = 0;
        $orders = [];
        foreach ((array) $rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($total === 0) {
                $total = (int) ($row['total'] ?? 0);
            }
            unset($row['total']);
            $orders[] = $row;
        }

        return [$orders, $total];
    }

    /**
     * Сводка по успешным оплатам для верхней панели админки.
     *
     * Суммы группируются по валюте, чтобы рубли и доллары не складывались.
     *
     * @return array{paid_count: int, totals: list<array{currency: string, paid_amount: int, month_amount: int}>}
     */
    public function summary(): array
    {
        $rows = $this->db->run(
            "SELECT `currency`,
                    COUNT(*) AS `cnt`,
                    COALESCE(SUM(`amount`), 0) AS `paid_amount`,
                    COALESCE(SUM(CASE WHEN `paid_at` >= DATE_FORMAT(NOW(), '%Y-%m-01') THEN `amount` ELSE 0 END), 0) AS `month_amount`
             FROM `" . self::TABLE . "`
             WHERE `status` = ?
             GROUP BY `currency`
             ORDER BY `currency` ASC",
            [self::STATUS_PAID]
        )->fetchAll();

        $count = 0;
        $totals = [];
        foreach ((array) $rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $count += (int) ($row['cnt'] ?? 0);
            $totals[] = [
                'currency' => (string) ($row['currency'] ?? 'RUB'),
                'paid_amount' => (int) ($row['paid_amount'] ?? 0),
                'month_amount' => (int) ($row['month_amount'] ?? 0),
            ];
        }

        return ['paid_count' => $count, 'totals' => $totals];
    }

    private static function escapeLike(string $value): string
    {
        return addcslashes($value, "\\%_");
    }
}
