<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\Db;

/**
 * Счётчик попыток на существующей таблице `rate_limits`.
 *
 * Ключ вида «login:127.0.0.1» разбивается на действие и идентификатор (обычно IP).
 * Окно — секунды: попытки группируются в фиксированные интервалы, поэтому
 * инкремент счётчика атомарен (один INSERT ... ON DUPLICATE KEY UPDATE).
 */
final class Throttle
{
    /** Учесть попытку: false, если лимит исчерпан. */
    public static function attempt(string $key, int $max, int $windowSeconds): bool
    {
        [$action, $identifier] = self::split($key);
        $windowSeconds = max(60, $windowSeconds);

        // Начало текущего фиксированного окна: одно и то же значение для всех
        // попыток внутри него, поэтому уникальный ключ срабатывает.
        $windowStart = date('Y-m-d H:i:s', (int) (floor(time() / $windowSeconds) * $windowSeconds));

        Db::run(
            'INSERT INTO `rate_limits` (`identifier`, `endpoint_action`, `window_start`, `request_count`)
             VALUES (?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE `request_count` = `request_count` + 1',
            [$identifier, $action, $windowStart]
        );

        $count = (int) Db::run(
            'SELECT `request_count` FROM `rate_limits`
             WHERE `identifier` = ? AND `endpoint_action` = ? AND `window_start` = ?',
            [$identifier, $action, $windowStart]
        )->fetchColumn();

        return $count <= $max;
    }

    /** Сбросить счётчик (например, после успешного входа). */
    public static function clear(string $key): void
    {
        [$action, $identifier] = self::split($key);

        Db::run(
            'DELETE FROM `rate_limits` WHERE `identifier` = ? AND `endpoint_action` = ?',
            [$identifier, $action]
        );
    }

    /**
     * IP клиента. За обратным прокси берётся адрес из X-Forwarded-For,
     * но только если соединение пришло с доверенного адреса из TRUSTED_PROXIES.
     */
    public static function ip(): string
    {
        $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $client = $remote;

        if ($remote !== '' && self::isTrustedProxy($remote)) {
            $forwarded = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');

            foreach (array_reverse(array_map('trim', explode(',', $forwarded))) as $candidate) {
                if (filter_var($candidate, FILTER_VALIDATE_IP) === false) {
                    continue;
                }

                if (!self::isTrustedProxy($candidate)) {
                    $client = $candidate;
                    break;
                }
            }
        }

        return mb_substr($client !== '' ? $client : 'unknown', 0, 45);
    }

    /** Адрес входит в список доверенных прокси (IP или CIDR). */
    private static function isTrustedProxy(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $list = trim((string) (getenv('TRUSTED_PROXIES') ?: ''));
        if ($list === '') {
            return false;
        }

        foreach (explode(',', $list) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }

            if (str_contains($entry, '/') ? self::inCidr($ip, $entry) : $entry === $ip) {
                return true;
            }
        }

        return false;
    }

    /** Проверка вхождения адреса в подсеть IPv4/IPv6. */
    private static function inCidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);
        if (count($parts) !== 2) {
            return false;
        }

        $subnet = inet_pton($parts[0]);
        $address = inet_pton($ip);
        $bits = (int) $parts[1];

        if ($subnet === false || $address === false || strlen($subnet) !== strlen($address)) {
            return false;
        }

        $maxBits = strlen($address) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        if ($bytes > 0 && substr($address, 0, $bytes) !== substr($subnet, 0, $bytes)) {
            return false;
        }

        $remainder = $bits % 8;
        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($address[$bytes]) & $mask) === (ord($subnet[$bytes]) & $mask);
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
