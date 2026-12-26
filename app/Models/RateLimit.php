<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Счётчик попыток на таблице `rate_limits` (троттлинг).
 *
 * Ключ разделяется на действие и идентификатор в вызывающем сервисе;
 * здесь — только атомарные операции со счётчиком в фиксированном окне.
 */
final class RateLimit
{
    private const TABLE = 'rate_limits';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Увеличить счётчик в окне и вернуть новое значение.
     *
     * Инкремент атомарен (один INSERT ... ON DUPLICATE KEY UPDATE).
     */
    public function increment(string $identifier, string $action, string $windowStart): int
    {
        $this->db->run(
            'INSERT INTO `' . self::TABLE . '` (`identifier`, `endpoint_action`, `window_start`, `request_count`)
             VALUES (?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE `request_count` = `request_count` + 1',
            [$identifier, $action, $windowStart]
        );

        $count = $this->db->run(
            'SELECT `request_count` FROM `' . self::TABLE . '`
             WHERE `identifier` = ? AND `endpoint_action` = ? AND `window_start` = ?',
            [$identifier, $action, $windowStart]
        )->fetchColumn();

        return (int) $count;
    }

    /** Сбросить счётчики действия для идентификатора. */
    public function clear(string $identifier, string $action): void
    {
        $this->db->run(
            'DELETE FROM `' . self::TABLE . '` WHERE `identifier` = ? AND `endpoint_action` = ?',
            [$identifier, $action]
        );
    }

    /** Удалить счётчики старше суток. Возвращает число удалённых строк. */
    public function purgeOld(): int
    {
        return (int) $this->db->run(
            'DELETE FROM `' . self::TABLE . '` WHERE `window_start` < DATE_SUB(NOW(), INTERVAL 1 DAY)'
        )->rowCount();
    }
}
