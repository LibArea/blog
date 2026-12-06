<?php

declare(strict_types=1);

namespace App\Services\Security;

use Hleb\Static\DB;

/**
 * Счётчик попыток на существующей таблице `rate_limits`.
 *
 * Ключ вида «login:127.0.0.1» разбивается на действие и идентификатор (обычно IP).
 * Окно — секунды; после его истечения счётчик начинается заново.
 */
final class Throttle
{
    /** Учесть попытку: false, если лимит исчерпан. */
    public static function attempt(string $key, int $max, int $windowSeconds): bool
    {
        [$action, $identifier] = self::split($key);
        $windowSeconds = max(60, $windowSeconds);

        $row = DB::run(
            'SELECT `id`, `request_count` FROM `rate_limits`
             WHERE `identifier` = ? AND `endpoint_action` = ?
               AND `window_start` > DATE_SUB(NOW(), INTERVAL ? SECOND)
             ORDER BY `id` DESC LIMIT 1',
            [$identifier, $action, $windowSeconds]
        )->fetch();

        if (!is_array($row) || $row === []) {
            DB::run(
                'INSERT INTO `rate_limits` (`identifier`, `endpoint_action`, `window_start`, `request_count`)
                 VALUES (?, ?, NOW(), 1)',
                [$identifier, $action]
            );

            return true;
        }

        if ((int) $row['request_count'] >= $max) {
            return false;
        }

        DB::run('UPDATE `rate_limits` SET `request_count` = `request_count` + 1 WHERE `id` = ?', [(int) $row['id']]);

        return true;
    }

    /** Сбросить счётчик (например, после успешного входа). */
    public static function clear(string $key): void
    {
        [$action, $identifier] = self::split($key);

        DB::run(
            'DELETE FROM `rate_limits` WHERE `identifier` = ? AND `endpoint_action` = ?',
            [$identifier, $action]
        );
    }

    /** IP клиента. */
    public static function ip(): string
    {
        return mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 45);
    }

    /** @return array{0:string,1:string} */
    private static function split(string $key): array
    {
        $parts = explode(':', $key, 2);

        return [
            mb_substr($parts[0] !== '' ? $parts[0] : 'general', 0, 100),
            mb_substr($parts[1] ?? '', 0, 255),
        ];
    }
}
