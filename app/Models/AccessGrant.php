<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Выданные доступы к платному контенту.
 *
 * Право действует, пока не отозвано (`revoked_at`) и не истекло (`expires_at`).
 * Для разовой покупки записи срок не задаётся.
 */
final class AccessGrant
{
    public const TABLE = 'access_grants';

    public const RESOURCE_POST = 'post';

    public const TYPE_PURCHASE = 'purchase';

    public const TYPE_SUBSCRIPTION = 'subscription';

    public const TYPE_MANUAL = 'manual';

    public function __construct(private readonly Database $db)
    {
    }

    public function grant(
        int $userId,
        string $resourceType,
        int $resourceId,
        string $grantType = self::TYPE_PURCHASE,
        ?int $orderId = null,
        ?string $expiresAt = null
    ): int {
        if ($userId < 1 || $resourceId < 1 || trim($resourceType) === '') {
            return 0;
        }

        $this->db->run(
            "INSERT INTO `" . self::TABLE . "`
                (`user_id`, `resource_type`, `resource_id`, `grant_type`, `order_id`, `expires_at`, `created_at`)
             VALUES (?, ?, ?, ?, ?, ?, NOW())",
            [
                $userId,
                $resourceType,
                $resourceId,
                $grantType !== '' ? $grantType : self::TYPE_PURCHASE,
                $orderId,
                $expiresAt,
            ]
        );

        return $this->db->lastId();
    }

    public function hasActive(int $userId, string $resourceType, int $resourceId): bool
    {
        if ($userId < 1 || $resourceId < 1 || $resourceType === '') {
            return false;
        }

        $found = $this->db->run(
            "SELECT 1 FROM `" . self::TABLE . "`
             WHERE `user_id` = ? AND `resource_type` = ? AND `resource_id` = ?
               AND `revoked_at` IS NULL
               AND (`expires_at` IS NULL OR `expires_at` > NOW())
             LIMIT 1",
            [$userId, $resourceType, $resourceId]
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
            "SELECT `id`, `user_id`, `resource_type`, `resource_id`, `grant_type`,
                    `order_id`, `expires_at`, `revoked_at`, `created_at`
             FROM `" . self::TABLE . "`
             WHERE `order_id` = ?
             ORDER BY `id` ASC",
            [$orderId]
        )->fetchAll();

        return array_values((array) $rows);
    }

    public function revokeByOrder(int $orderId): void
    {
        if ($orderId < 1) {
            return;
        }

        $this->db->run(
            "UPDATE `" . self::TABLE . "`
             SET `revoked_at` = NOW()
             WHERE `order_id` = ? AND `revoked_at` IS NULL",
            [$orderId]
        );
    }
}
