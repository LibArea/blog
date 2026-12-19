<?php

declare(strict_types=1);

namespace App\Services\I18n;

/**
 * Выбор формы множественного числа по правилу локали.
 *
 * Правило задаётся в config/i18n.php (`plural`). Сейчас поддержаны русская
 * и английская схемы; новая языковая семья добавляется методом в match(),
 * не затрагивая TranslatorService и словари.
 */
final class PluralRules
{
    public static function index(string $rule, int $count): int
    {
        $count = abs($count);

        return match ($rule) {
            'ru' => self::russian($count),
            default => $count === 1 ? 0 : 1,
        };
    }

    private static function russian(int $count): int
    {
        $n100 = $count % 100;
        $n10 = $count % 10;

        if ($n10 === 1 && $n100 !== 11) {
            return 0;
        }
        if ($n10 >= 2 && $n10 <= 4 && ($n100 < 12 || $n100 > 14)) {
            return 1;
        }

        return 2;
    }
}
