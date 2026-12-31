<?php

declare(strict_types=1);

use App\Models\EntryQuery;
use App\Models\Settings;
use App\Services\Admin\LegalPages;
use App\Services\Consent\Consent;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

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
        $settings = SettingsFactory::make();
        $consent = new Consent(
            new LegalPages(new EntryQuery(new MockDatabase()), $settings, new \App\Services\Security\Captcha($settings)),
            $settings,
            new \App\Services\Analytics\Analytics($settings),
        );

        self::assertSame('', $consent->head());
    }
}
