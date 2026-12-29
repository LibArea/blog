<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Попытки оплаты у внешнего провайдера.
 *
 * Один заказ может иметь несколько попыток; успешной считается только
 * подтверждённая платёжным шлюзом попытка.
 */
final class Payment
{
    public const TABLE = 'payments';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REFUNDED = 'refunded';

    public function __construct(private readonly Database $db)
    {
    }

    public function create(
        int $orderId,
        string $provider,
        string $providerPaymentId,
        int $amount,
        string $currency,
        ?string $confirmationUrl = null
    ): int {
        $this->db->run(
            "INSERT INTO `" . self::TABLE . "`
                (`order_id`, `provider`, `provider_payment_id`, `status`, `amount`, `currency`,
                 `confirmation_url`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())",
            [
                $orderId,
                $provider,
                $providerPaymentId,
                self::STATUS_PENDING,
                $amount,
                $currency,
                $confirmationUrl,
            ]
        );

        return $this->db->lastId();
    }

    /** @return array<string, mixed>|null */
    public function findByProvider(string $provider, string $providerPaymentId): ?array
    {
        if ($provider === '' || $providerPaymentId === '') {
            return null;
        }

        $row = $this->db->run(
            "SELECT `id`, `order_id`, `provider`, `provider_payment_id`, `status`,
                    `amount`, `currency`, `confirmation_url`, `created_at`, `updated_at`, `paid_at`
             FROM `" . self::TABLE . "`
             WHERE `provider` = ? AND `provider_payment_id` = ?
             LIMIT 1",
            [$provider, $providerPaymentId]
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * То же, что findByProvider(), но с блокировкой строки на время транзакции
     * (SELECT ... FOR UPDATE) — для повторной сверки после конкурентного
     * подтверждения того же платежа.
     *
     * @return array<string, mixed>|null
     */
    public function lockByProvider(string $provider, string $providerPaymentId): ?array
    {
        if ($provider === '' || $providerPaymentId === '') {
            return null;
        }

        $row = $this->db->run(
            "SELECT `id`, `order_id`, `provider`, `provider_payment_id`, `status`,
                    `amount`, `currency`, `confirmation_url`, `created_at`, `updated_at`, `paid_at`
             FROM `" . self::TABLE . "`
             WHERE `provider` = ? AND `provider_payment_id` = ?
             LIMIT 1 FOR UPDATE",
            [$provider, $providerPaymentId]
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forOrder(int $orderId): array
    {
        if ($orderId < 1) {
            return [];
        }

        $rows = $this->db->run(
            "SELECT `id`, `order_id`, `provider`, `provider_payment_id`, `status`,
                    `amount`, `currency`, `confirmation_url`, `created_at`, `updated_at`, `paid_at`
             FROM `" . self::TABLE . "`
             WHERE `order_id` = ?
             ORDER BY `id` DESC",
            [$orderId]
        )->fetchAll();

        return array_values((array) $rows);
    }

    public function markSucceeded(int $id): bool
    {
        if ($id < 1) {
            return false;
        }

        $statement = $this->db->run(
            "UPDATE `" . self::TABLE . "`
             SET `status` = ?, `paid_at` = NOW(), `updated_at` = NOW()
             WHERE `id` = ? AND `status` IN (?, ?)",
            [self::STATUS_SUCCEEDED, $id, self::STATUS_PENDING, self::STATUS_FAILED]
        );

        return $statement->rowCount() > 0;
    }

    public function markFailed(int $id): bool
    {
        if ($id < 1) {
            return false;
        }

        $statement = $this->db->run(
            "UPDATE `" . self::TABLE . "`
             SET `status` = ?, `updated_at` = NOW()
             WHERE `id` = ? AND `status` = ?",
            [self::STATUS_FAILED, $id, self::STATUS_PENDING]
        );

        return $statement->rowCount() > 0;
    }

    /** Зафиксировать окончательную отмену попытки, подтверждённую провайдером. */
    public function markCancelled(int $id): bool
    {
        if ($id < 1) {
            return false;
        }

        $statement = $this->db->run(
            "UPDATE `" . self::TABLE . "`
             SET `status` = ?, `updated_at` = NOW()
             WHERE `id` = ? AND `status` = ?",
            [self::STATUS_CANCELLED, $id, self::STATUS_PENDING]
        );

        return $statement->rowCount() > 0;
    }

    /** Есть ли у заказа другая действующая попытка (ожидание или успех). */
    public function hasActiveForOrder(int $orderId, int $exceptId = 0): bool
    {
        if ($orderId < 1) {
            return false;
        }

        $found = $this->db->run(
            "SELECT 1 FROM `" . self::TABLE . "`
             WHERE `order_id` = ? AND `id` <> ? AND `status` IN (?, ?)
             LIMIT 1",
            [$orderId, $exceptId, self::STATUS_PENDING, self::STATUS_SUCCEEDED]
        )->fetchColumn();

        return $found !== false && $found !== null;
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
            [self::STATUS_REFUNDED, $id, self::STATUS_SUCCEEDED]
        );

        return $statement->rowCount() > 0;
    }
}
