<?php

declare(strict_types=1);

use App\Services\Db\DbTimeZone;
use PHPUnit\Framework\TestCase;

final class DbTimeZoneTest extends TestCase
{
    public function testOffsetForKnownZones(): void
    {
        $this->assertSame('+03:00', DbTimeZone::offset('Europe/Moscow'));
        $this->assertSame('+00:00', DbTimeZone::offset('UTC'));
        $this->assertSame('-05:00', DbTimeZone::offset('America/New_York', 1700000000));
        $this->assertSame('+05:30', DbTimeZone::offset('Asia/Kolkata'));
    }

    public function testInvalidZoneFallsBackToDefault(): void
    {
        $this->assertSame(
            DbTimeZone::offset(DbTimeZone::DEFAULT_TIMEZONE),
            DbTimeZone::offset('Not/AZone')
        );
        $this->assertSame(
            DbTimeZone::offset(DbTimeZone::DEFAULT_TIMEZONE),
            DbTimeZone::offset('')
        );
    }

    public function testInitCommandIsSqlLiteral(): void
    {
        $this->assertSame("SET time_zone = '+03:00'", DbTimeZone::initCommand('Europe/Moscow'));
    }

    public function testPdoOptionsExposeInitCommand(): void
    {
        $options = DbTimeZone::pdoOptions('Europe/Moscow');

        if (!defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
            $this->assertSame([], $options);

            return;
        }

        $this->assertSame("SET time_zone = '+03:00'", $options[PDO::MYSQL_ATTR_INIT_COMMAND]);
    }
}
