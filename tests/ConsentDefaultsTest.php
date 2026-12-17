<?php

declare(strict_types=1);

use App\Models\Settings;
use App\Services\Consent\Consent;
use PHPUnit\Framework\TestCase;

/** Настройки согласия на cookies и безопасное поведение без них. */
final class ConsentDefaultsTest extends TestCase
{
    public function testConsentDefaultsExist(): void
    {
        self::assertSame('1', Settings::DEFAULTS['consent.enabled'] ?? null);
        self::assertSame('1', Settings::DEFAULTS['consent.version'] ?? null);
    }

    public function testHeadIsEmptyWithoutConfiguredCounters(): void
    {
        self::assertSame('', Consent::head());
    }
}
