<?php

declare(strict_types=1);

use App\Models\Db;
use App\Repositories\SettingsLocator;
use App\Services\Payments\DonationSettings;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

/**
 * Режим донатов сайта: author | site | off.
 */
final class DonationSettingsTest extends TestCase
{
    protected function tearDown(): void
    {
        Db::setAdapter(null);
        SettingsLocator::reset();
    }

    public function testNormalizeKeepsKnownModesAndFallsBackToAuthor(): void
    {
        $this->assertSame('author', DonationSettings::normalize('author'));
        $this->assertSame('site', DonationSettings::normalize('site'));
        $this->assertSame('off', DonationSettings::normalize('off'));
        $this->assertSame('author', DonationSettings::normalize(' OFF '));
        $this->assertSame('author', DonationSettings::normalize('unknown'));
        $this->assertSame('author', DonationSettings::normalize(''));
    }

    public function testModeAndEnabledReadSettings(): void
    {
        foreach (['author' => true, 'site' => true, 'off' => false] as $mode => $enabled) {
            Db::setAdapter(new MockDatabase([
                'SELECT `setting_key`' => [
                    ['setting_key' => 'site.donate_mode', 'setting_value' => $mode],
                ],
            ]));
            SettingsLocator::reset();

            $this->assertSame($mode, DonationSettings::mode());
            $this->assertSame($enabled, DonationSettings::enabled());
        }
    }

    public function testInvalidStoredModeFallsBackToAuthor(): void
    {
        Db::setAdapter(new MockDatabase([
            'SELECT `setting_key`' => [
                ['setting_key' => 'site.donate_mode', 'setting_value' => 'pay-everyone'],
            ],
        ]));
        SettingsLocator::reset();

        $this->assertSame('author', DonationSettings::mode());
    }
}
