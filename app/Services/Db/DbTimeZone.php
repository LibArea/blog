<?php

declare(strict_types=1);

namespace App\Services\Db;

use PDO;

/**
 * Часовой пояс соединения MySQL.
 *
 * Даты в проекте пишутся двумя путями: из PHP (`date()`) и из SQL (`NOW()`),
 * а сравниваются между собой прямо в запросах (`published_at <= NOW()`).
 * Если пояс сервера MySQL отличается от пояса приложения, запись, сделанная
 * по PHP-времени, выглядит «из будущего» и пропадает из выдачи. Поэтому при
 * подключении пояс сессии выставляется по `APP_TIMEZONE`.
 */
final class DbTimeZone
{
    public const DEFAULT_TIMEZONE = 'Europe/Moscow';

    /** Смещение пояса в формате MySQL: '+03:00'. */
    public static function offset(?string $timezone = null, ?int $timestamp = null): string
    {
        $zone = new \DateTimeZone(self::resolve($timezone));
        $moment = $timestamp === null
            ? new \DateTimeImmutable('now', $zone)
            : (new \DateTimeImmutable('@' . $timestamp))->setTimezone($zone);

        $seconds = $zone->getOffset($moment);
        $sign = $seconds < 0 ? '-' : '+';
        $seconds = abs($seconds);

        return sprintf('%s%02d:%02d', $sign, intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }

    /** Команда, выравнивающая пояс сессии MySQL. */
    public static function initCommand(?string $timezone = null, ?int $timestamp = null): string
    {
        return "SET time_zone = '" . self::offset($timezone, $timestamp) . "'";
    }

    /**
     * Опции PDO, применяющие пояс при подключении.
     *
     * Смещение, а не именованная зона: таблицы зон MySQL на хостингах
     * часто не заполнены, а `+03:00` работает всегда.
     *
     * @return array<int, string>
     */
    public static function pdoOptions(?string $timezone = null, ?int $timestamp = null): array
    {
        if (!\defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
            return [];
        }

        return [PDO::MYSQL_ATTR_INIT_COMMAND => self::initCommand($timezone, $timestamp)];
    }

    /** Пояс приложения или запасное значение, если он задан неверно. */
    private static function resolve(?string $timezone): string
    {
        $timezone = \trim((string) $timezone);

        try {
            new \DateTimeZone($timezone);
        } catch (\Exception) {
            return self::DEFAULT_TIMEZONE;
        }

        return $timezone;
    }
}
