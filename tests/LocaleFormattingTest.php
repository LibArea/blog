<?php

declare(strict_types=1);

use App\Services\I18n\LocaleFormatter;
use App\Services\I18n\PluralRules;
use PHPUnit\Framework\TestCase;

/**
 * Форматирование чисел, валют и выбор плюральной формы по локали.
 */
final class LocaleFormattingTest extends TestCase
{
    public function testNumberFormattingUsesLocaleSeparators(): void
    {
        $this->assertSame('1 234,50', LocaleFormatter::number(1234.5, 2, 'ru'));
        $this->assertSame('1,234.50', LocaleFormatter::number(1234.5, 2, 'en'));
        $this->assertSame('100 000', LocaleFormatter::number(100000, 0, 'ru'));
        $this->assertSame('1 000,00', LocaleFormatter::number(1000, 2, 'ru'));
    }

    public function testCurrencyFormattingUsesLocalePattern(): void
    {
        $this->assertSame('299,00 ₽', LocaleFormatter::currency(29900, 'RUB', 'ru'));
        $this->assertSame('299,50 $', LocaleFormatter::currency(29950, 'USD', 'ru'));
        $this->assertSame('$299.50', LocaleFormatter::currency(29950, 'USD', 'en'));
        $this->assertSame('₽299.00', LocaleFormatter::currency(29900, 'RUB', 'en'));
        $this->assertSame('1 000,00 ₽', LocaleFormatter::currency(100000, 'RUB', 'ru'));
    }

    public function testUnknownLocaleFallsBackToDefault(): void
    {
        $this->assertSame('1 234,50', LocaleFormatter::number(1234.5, 2, 'de'));
    }

    public function testPluralRulesForRussianAndEnglish(): void
    {
        $this->assertSame([0, 1, 2, 2, 0, 1, 2], array_map(
            static fn (int $n): int => PluralRules::index('ru', $n),
            [1, 2, 5, 11, 21, 22, 25]
        ));

        $this->assertSame(2, PluralRules::index('ru', 11));
        $this->assertSame(2, PluralRules::index('ru', 111));
        $this->assertSame([0, 1, 1], array_map(
            static fn (int $n): int => PluralRules::index('en', $n),
            [1, 2, 5]
        ));
    }
}
