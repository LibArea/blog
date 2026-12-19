<?php

declare(strict_types=1);

namespace App\Services\I18n;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Локализованные даты для шаблонов.
 *
 * Форматы и названия месяцев берутся из config/i18n.php, поэтому новый язык
 * добавляется конфигурацией. ext-intl не требуется.
 *
 * Стили:
 *  - `short`      — 09.12.2026 / 12/09/2026
 *  - `short_time` — 09.12.2026 14:05 / 12/09/2026 14:05
 *  - `time`       — 14:05
 *  - `long`       — 9 декабря 2026 / December 9, 2026
 *  - `long_time`  — 9 декабря 2026, 14:05 / December 9, 2026, 14:05
 *  - `month_year` — декабрь 2026 / December 2026
 */
final class DateFormatter
{
    public static function format(mixed $value, string $style = 'short_time', ?string $locale = null): string
    {
        $date = self::toDate($value);
        if ($date === null) {
            return '';
        }

        $localeObject = Locales::get($locale ?? TranslatorService::instance()->locale());
        $style = match ($style) {
            'short' => 'date_short',
            'time' => 'date_time',
            'long' => 'date_long',
            'long_time' => 'date_long_time',
            'month_year' => 'date_month_year',
            default => 'date_short_time',
        };

        $pattern = (string) $localeObject->format($style, $localeObject->format('date_short_time', 'd.m.Y H:i'));

        return self::applyPattern($pattern, $date, $localeObject);
    }

    /**
     * Относительное время «в стиле Хабра».
     *
     * - сегодня   → «сегодня в 10:11» / Today at 10:11
     * - вчера    → «вчера в 10:11» / Yesterday at 10:11
     * - иначе    → обычная локализованная дата
     *
     * @return array{label: string, absolute: string}|null
     */
    public static function relative(mixed $value, ?string $locale = null, bool $withTime = true): ?array
    {
        $date = self::toDate($value);
        if ($date === null) {
            return null;
        }

        $localeObject = Locales::get($locale ?? TranslatorService::instance()->locale());
        $now = new DateTimeImmutable();
        $today = $now->setTime(0, 0);
        $thatDay = $date->setTime(0, 0);
        $days = (int) ($today->diff($thatDay)->format('%r%a'));
        $time = $date->format('H:i');

        if ($days === 0) {
            $label = self::relativeLabel($localeObject, 'today', 'today_time', $time, $withTime);

            return ['label' => $label, 'absolute' => self::format($date, 'short_time', $localeObject->code())];
        }

        if ($days === -1) {
            $label = self::relativeLabel($localeObject, 'yesterday', 'yesterday_time', $time, $withTime);

            return ['label' => $label, 'absolute' => self::format($date, 'short_time', $localeObject->code())];
        }

        return [
            'label' => self::format($date, 'short', $localeObject->code()),
            'absolute' => self::format($date, 'short_time', $localeObject->code()),
        ];
    }

    private static function relativeLabel(
        Locale $locale,
        string $plainKey,
        string $timeKey,
        string $time,
        bool $withTime
    ): string {
        if (!$withTime) {
            return (string) $locale->format($plainKey, $plainKey);
        }

        $pattern = (string) $locale->format($timeKey, '{time}');

        return str_replace('{time}', $time, $pattern);
    }

    private static function applyPattern(string $pattern, DateTimeImmutable $date, Locale $locale): string
    {
        $months = $locale->months();
        $nominative = $locale->monthsNominative();
        $month = (int) $date->format('n');
        if ($months === []) {
            $months = ['', '', '', '', '', '', '', '', '', '', '', ''];
        }
        if ($nominative === []) {
            $nominative = $months;
        }

        $tokens = [
            'd' => $date->format('d'),
            'j' => $date->format('j'),
            'm' => $date->format('m'),
            'n' => $date->format('n'),
            'Y' => $date->format('Y'),
            'y' => $date->format('y'),
            'H' => $date->format('H'),
            'i' => $date->format('i'),
            's' => $date->format('s'),
            'F' => $months[$month - 1] ?? '',
            'M' => $nominative[$month - 1] ?? '',
        ];

        $out = '';
        $length = strlen($pattern);
        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];
            $out .= array_key_exists($char, $tokens) ? $tokens[$char] : $char;
        }

        return $out;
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
