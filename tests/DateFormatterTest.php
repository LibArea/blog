<?php

declare(strict_types=1);

use App\Services\I18n\DateFormatter;
use PHPUnit\Framework\TestCase;

final class DateFormatterTest extends TestCase
{
    private const DATE = '2026-12-09 14:05:00';

    public function testShortFormats(): void
    {
        $this->assertSame('09.12.2026', DateFormatter::format(self::DATE, 'short', 'ru'));
        $this->assertSame('09.12.2026 14:05', DateFormatter::format(self::DATE, 'short_time', 'ru'));
        $this->assertSame('14:05', DateFormatter::format(self::DATE, 'time', 'ru'));
    }

    public function testLongFormatsUseLocaleMonths(): void
    {
        $this->assertSame('9 декабря 2026', DateFormatter::format(self::DATE, 'long', 'ru'));
        $this->assertSame('9 декабря 2026, 14:05', DateFormatter::format(self::DATE, 'long_time', 'ru'));
        $this->assertSame('December 9, 2026', DateFormatter::format(self::DATE, 'long', 'en'));
        $this->assertSame('December 9, 2026, 14:05', DateFormatter::format(self::DATE, 'long_time', 'en'));
        $this->assertSame('December 2026', DateFormatter::format(self::DATE, 'month_year', 'en'));
        $this->assertSame('12/09/2026', DateFormatter::format(self::DATE, 'short', 'en'));
        $this->assertSame('12/09/2026 14:05', DateFormatter::format(self::DATE, 'short_time', 'en'));
    }

    public function testMonthYearIsNominative(): void
    {
        $this->assertSame('декабрь 2026', DateFormatter::format(self::DATE, 'month_year', 'ru'));
        $this->assertSame('январь 2026', DateFormatter::format('2026-01-15', 'month_year', 'ru'));
    }

    public function testUnknownLocaleFallsBackToRussian(): void
    {
        $this->assertSame('9 декабря 2026', DateFormatter::format(self::DATE, 'long', 'de'));
    }

    public function testEmptyAndBrokenValues(): void
    {
        $this->assertSame('', DateFormatter::format(null));
        $this->assertSame('', DateFormatter::format(''));
        $this->assertSame('', DateFormatter::format('не дата'));
    }

    public function testAcceptsTimestampAndDateObject(): void
    {
        $timestamp = (new DateTimeImmutable('2026-12-09 14:05:00'))->getTimestamp();

        $this->assertSame('09.12.2026', DateFormatter::format($timestamp, 'short', 'ru'));
        $this->assertSame('9 декабря 2026', DateFormatter::format(new DateTimeImmutable(self::DATE), 'long', 'ru'));
    }

    public function testRelativeTodayAndYesterday(): void
    {
        $now = (new DateTimeImmutable())->setTime(10, 11);

        $today = DateFormatter::relative($now, 'ru');
        $this->assertSame('сегодня в 10:11', $today['label']);

        $yesterday = DateFormatter::relative($now->modify('-1 day'), 'ru');
        $this->assertSame('вчера в 10:11', $yesterday['label']);

        $older = DateFormatter::relative('2026-11-01 14:00:00', 'ru');
        $this->assertSame('01.11.2026', $older['label']);
    }

    public function testRelativeEnglish(): void
    {
        $now = (new DateTimeImmutable())->setTime(10, 11);

        $this->assertSame('Today at 10:11', DateFormatter::relative($now, 'en')['label']);
        $this->assertSame('Yesterday at 10:11', DateFormatter::relative($now->modify('-1 day'), 'en')['label']);
    }

    public function testRelativeNullReturnsNull(): void
    {
        $this->assertNull(DateFormatter::relative('', 'ru'));
    }
}
