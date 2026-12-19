<?php

declare(strict_types=1);

namespace App\Services\I18n;

/**
 * Форматирование чисел и валют по настройкам локали.
 *
 * Работает без расширения ext-intl: разделители, число знаков после запятой
 * и шаблон вывода суммы описаны в config/i18n.php.
 */
final class LocaleFormatter
{
    public static function number(int|float $number, int $decimals = 0, ?string $locale = null): string
    {
        $localeObject = Locales::get($locale ?? TranslatorService::instance()->locale());
        $decimals = max(0, min(6, $decimals));
        $decimalSeparator = (string) $localeObject->format('decimal_separator', '.');
        $thousandsSeparator = (string) $localeObject->format('thousands_separator', '');

        return number_format((float) $number, $decimals, $decimalSeparator, $thousandsSeparator);
    }

    /** Сумма в копейках/центах в формате локали: 29900, RUB → 299,00 ₽ / ₽299.00. */
    public static function currency(int $amountMinor, string $currency, ?string $locale = null): string
    {
        $localeObject = Locales::get($locale ?? TranslatorService::instance()->locale());
        $currency = strtoupper(trim($currency));
        if ($currency === '') {
            $currency = 'RUB';
        }

        $decimals = (int) $localeObject->format('currency_decimals', 2);
        $value = self::number($amountMinor / 100, $decimals, $localeObject->code());
        $symbol = $localeObject->currencySymbol($currency);
        $pattern = (string) $localeObject->format('currency_pattern', '{value} {symbol}');

        return str_replace(['{value}', '{symbol}'], [$value, $symbol], $pattern);
    }
}
