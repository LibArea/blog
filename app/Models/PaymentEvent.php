<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Журнал входящих событий платёжных шлюзов.
 *
 * Служит для разбора спорных оплат и защиты от повторной обработки
 * вебхуков с одинаковым внешним идентификатором события.
 */
final class PaymentEvent
{
    public const TABLE = 'payment_events';

    public function __construct(private readonly Database $db)
    {
    }

    public function log(
        ?int $orderId,
        ?int $paymentId,
        string $provider,
        ?string $externalEventId,
        string $eventType,
        string $payload,
        bool $processed = false
    ): bool {
        if ($provider === '' || $eventType === '') {
            return false;
        }

        $statement = $this->db->run(
            "INSERT IGNORE INTO `" . self::TABLE . "`
                (`order_id`, `payment_id`, `provider`, `external_event_id`, `event_type`,
                 `payload`, `processed_at`, `created_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())",
            [
                $orderId,
                $paymentId,
                $provider,
                $externalEventId,
                $eventType,
                $payload,
                $processed ? date('Y-m-d H:i:s') : null,
            ]
        );

        return $statement->rowCount() > 0;
    }

    public function has(string $provider, string $externalEventId): bool
    {
        if ($provider === '' || $externalEventId === '') {
            return false;
        }

        $found = $this->db->run(
            "SELECT 1 FROM `" . self::TABLE . "`
             WHERE `provider` = ? AND `external_event_id` = ?
             LIMIT 1",
            [$provider, $externalEventId]
        )->fetchColumn();

        return $found !== false && $found !== null;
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
            "SELECT `id`, `order_id`, `payment_id`, `provider`, `external_event_id`,
                    `event_type`, `payload`, `processed_at`, `created_at`
             FROM `" . self::TABLE . "`
             WHERE `order_id` = ?
             ORDER BY `id` DESC",
            [$orderId]
        )->fetchAll();

        return array_values((array) $rows);
    }
}
