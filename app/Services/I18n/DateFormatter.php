<?php

declare(strict_types=1);

namespace App\Services\I18n;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Локализованные даты для шаблонов.
 *
 * Форматы:
 *  - `short`      — 09.12.2026
 *  - `short_time` — 09.12.2026 14:05
 *  - `time`       — 14:05
 *  - `long`       — 9 декабря 2026
 *  - `long_time`  — 9 декабря 2026, 14:05
 *  - `month_year` — декабрь 2026
 */
final class DateFormatter
{
    /** @var array<string, array<int, string>> */
    private const MONTHS = [
        'ru' => [
            'января', 'февраля', 'марта', 'апреля', 'мая', 'июня',
            'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря',
        ],
        'en' => [
            'January', 'February', 'March', 'April', 'May', 'June',
            'July', 'August', 'September', 'October', 'November', 'December',
        ],
    ];

    /** @var array<string, array<int, string>> */
    private const MONTHS_NOMINATIVE = [
        'ru' => [
            'январь', 'февраль', 'март', 'апрель', 'май', 'июнь',
            'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь',
        ],
    ];

    public static function format(mixed $value, string $style = 'short_time', string $locale = 'ru'): string
    {
        $date = self::toDate($value);
        if ($date === null) {
            return '';
        }

        $locale = isset(self::MONTHS[$locale]) ? $locale : 'ru';
        $month = (int) $date->format('n');
        $months = self::MONTHS[$locale];
        $nominative = self::MONTHS_NOMINATIVE[$locale] ?? $months;

        return match ($style) {
            'time' => $date->format('H:i'),
            'long' => $date->format('j') . ' ' . $months[$month - 1] . ' ' . $date->format('Y'),
            'long_time' => $date->format('j') . ' ' . $months[$month - 1] . ' ' . $date->format('Y')
                . ', ' . $date->format('H:i'),
            'month_year' => $nominative[$month - 1] . ' ' . $date->format('Y'),
            'short' => $date->format('d.m.Y'),
            default => $date->format('d.m.Y H:i'),
        };
    }

    /**
     * Относительное время «в стиле Хабра».
     *
     * - сегодня   → «сегодня в 10:11»
     * - вчера    → «вчера в 10:11»
     * - иначе    → обычная локализованная дата (без времени у older-дат)
     *
     * @return array{label: string, absolute: string}|null
     */
    public static function relative(mixed $value, string $locale = 'ru', bool $withTime = true): ?array
    {
        $date = self::toDate($value);
        if ($date === null) {
            return null;
        }

        $now = new DateTimeImmutable();
        $today = $now->setTime(0, 0);
        $thatDay = $date->setTime(0, 0);

        $days = (int) ($today->diff($thatDay)->format('%r%a'));

        $time = $date->format('H:i');

        if ($days === 0) {
            return [
                'label' => $locale === 'en'
                    ? ($withTime ? 'Today at ' . $time : 'Today')
                    : ($withTime ? 'сегодня в ' . $time : 'сегодня'),
                'absolute' => $date->format('d.m.Y H:i'),
            ];
        }

        if ($days === -1) {
            return [
                'label' => $locale === 'en'
                    ? ($withTime ? 'Yesterday at ' . $time : 'Yesterday')
                    : ($withTime ? 'вчера в ' . $time : 'вчера'),
                'absolute' => $date->format('d.m.Y H:i'),
            ];
        }

        // Старые даты — обычная дата (день месяц год), сегодня/вчера остаются «относительными».
        return [
            'label' => self::format($date, 'short', $locale),
            'absolute' => $date->format('d.m.Y H:i'),
        ];
    }

    private static function toDate(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        if (is_int($value)) {
            return (new DateTimeImmutable())->setTimestamp($value);
        }

        if (is_string($value) && trim($value) !== '') {
            try {
                return new DateTimeImmutable($value);
            } catch (\Exception) {
                return null;
            }
        }

        return null;
    }
}
