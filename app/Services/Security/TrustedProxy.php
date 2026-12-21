<?php

declare(strict_types=1);

namespace App\Services\Security;

/**
 * Доверенные обратные прокси из TRUSTED_PROXIES (IP или CIDR через запятую).
 *
 * Класс без зависимостей: подключается из SessionPolicy до старта фреймворка,
 * когда автозагрузчик ещё недоступен.
 */
final class TrustedProxy
{
    /** Адрес входит в список доверенных прокси (IP или CIDR). */
    public static function isTrusted(string $ip): bool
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
}
